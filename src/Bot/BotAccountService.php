<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/bot-platform.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\BotPlatform\Bot;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * 机器人账号解析服务。
 *
 * 机器人就是普通 Flarum 用户：账号的存在性由 users 表决定，接管状态
 * 由 lcoy_bot_accounts 决定，能力由用户所在分组的原生权限决定——本
 * 服务不做任何越权判断，只负责“谁被平台接管、当前是否可用”。
 */
class BotAccountService
{
    /**
     * 请求内快照：同一请求里可能连续派发多个事件（如发主题同时触发
     * Started 与 Posted），机器人账号列表只需查一次库。
     *
     * 任何写操作（注册/启停/编排/注销）与每个队列 Job 开始前都会
     * flush()，不会把旧快照带进 worker 的下一次执行。
     *
     * @var Collection<array-key, BotAccount>|null
     */
    private ?Collection $allCache = null;

    /** @var Collection<array-key, BotAccount>|null */
    private ?Collection $enabledCache = null;

    /** @var array<int, true>|null 机器人用户 ID 集合（判定 O(1)） */
    private ?array $botUserIds = null;

    private ?BotPolicyAcceptance $terms = null;

    public function __construct(?BotPolicyAcceptance $terms = null)
    {
        $this->terms = $terms;
    }

    /**
     * 清空请求内快照（写操作与队列 Job 入口调用）。
     */
    public function flush(): void
    {
        $this->allCache = null;
        $this->enabledCache = null;
        $this->botUserIds = null;
    }

    /**
     * 全部机器人账号（含已停用）。机器人账号通常个位数，事件热路径
     * 一次全量载入即可同时服务「筛选启用者」与「判定某用户是否机器人」。
     *
     * @return Collection<array-key, BotAccount>
     */
    public function allAccounts(): Collection
    {
        return $this->allCache ??= BotAccount::query()->get();
    }

    /**
     * 判断某个用户是否是被平台接管的机器人账号（复用请求内快照）。
     */
    public function isBotUser(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        if ($this->botUserIds === null) {
            $this->botUserIds = [];

            foreach ($this->allAccounts() as $account) {
                $this->botUserIds[(int) $account->user_id] = true;
            }
        }

        return isset($this->botUserIds[$userId]);
    }

    /**
     * 全部启用中的机器人账号（调度与事件分发用；按请求缓存一次查询）。
     *
     * @return Collection<array-key, BotAccount>
     */
    public function enabledAccounts(): Collection
    {
        return $this->enabledCache ??= $this->enabledQuery()->get();
    }

    public function enabledQuery(): Builder
    {
        return BotAccount::query()
            ->where(BotAccount::TABLE.'.is_enabled', true)
            // 用户已被删除（例如 GDPR 移除）时账号自动失效。
            ->whereExists(
                fn ($query) => $query->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', BotAccount::TABLE.'.user_id')
            );
    }

    /**
     * 机器人规模统计（总数 / 启用数）。
     *
     * 只读取 is_enabled 列，不加载 persona/task_config 等大字段；
     * 若当前请求已载入全部账号快照则直接复用，避免第二次查询。
     *
     * @return array{total: int, enabled: int}
     */
    public function accountCounts(): array
    {
        $rows = $this->allCache ?? BotAccount::query()->get(['is_enabled']);

        return [
            'total' => $rows->count(),
            'enabled' => $rows->filter(static fn (BotAccount $bot): bool => (bool) $bot->is_enabled)->count(),
        ];
    }

    /**
     * 管理界面用的账号清单（附带 users.username）。
     *
     * 按权重降序、创建序排列——管理 API 与编排面板共用同一查询口径，
     * 避免两处各写一遍 join/排序列造成漂移。
     *
     * @return Collection<int, BotAccount>
     */
    public function adminAccounts(): Collection
    {
        return BotAccount::query()
            ->leftJoin('users', 'users.id', '=', BotAccount::TABLE.'.user_id')
            ->orderByDesc(BotAccount::TABLE.'.priority')
            ->orderBy(BotAccount::TABLE.'.id')
            ->get([
                BotAccount::TABLE.'.*',
                'users.username',
            ]);
    }

    /**
     * 解析执行任务的 actor（机器人用户）。
     *
     * 返回 [User|null, 错误原因|null]：账号不存在/禁用/用户丢失时
     * actor 为 null，原因是一段可读文本（进入运行记录的 error 列）。
     *
     * 有意不在这里检查被禁言/停用等状态：这些属于 Flarum 原生授权
 * 的管辖范围，由 CapabilityGuard 走 User::can() 判定，错误信息
     * 同样可读且不会绕过授权。
     *
     * @return array{0: User|null, 1: string|null}
     */
    public function resolveActor(int $botUserId): array
    {
        // 执行期只需要启用状态，不读取 persona/task_config 等大字段。
        $account = BotAccount::query()
            ->where('user_id', $botUserId)
            ->first(['id', 'user_id', 'is_enabled']);

        if ($account === null) {
            return [null, sprintf('用户 #%d 不是已注册的机器人账号。', $botUserId)];
        }

        if (! $account->is_enabled) {
            return [null, sprintf('机器人账号（用户 #%d）已被管理员禁用。', $botUserId)];
        }

        $user = User::find($botUserId);

        if ($user === null) {
            return [null, sprintf('机器人账号（用户 #%d）对应的用户不存在，可能已被删除。', $botUserId)];
        }

        // 注册后若该用户被提升为管理员，Gate 会绕过全部策略；执行前再次拦截。
        if ($user->isAdmin()) {
            return [null, sprintf('机器人账号（用户 #%d）拥有管理员权限，已拒绝执行以避免绕过授权。', $botUserId)];
        }

        // 鉴权前的自愈：即使条款在运行时新增/更新，或接受记录被清理，
        // 也先补齐再让 CapabilityGuard 走原生权限检查，避免被降权为访客。
        // 上面已确认账号存在且启用，传 knownBot 跳过重复的账号查询。
        $this->terms?->ensureFor($user, true);

        return [$user, null];
    }

    /**
     * 按用户 ID 注册（或更新）机器人账号。
     *
     * @param int|null $priority 调度权重 1..100；null 表示新建用默认（50）、更新保持原值
     */
    public function upsert(
        int $userId,
        bool $enabled,
        ?string $persona,
        ?array $taskConfig,
        ?int $priority = null,
    ): BotAccount {
        // 显式逐属性赋值，不用 firstOrNew 的批量赋值：Flarum 的模型默认
        // 不允许 mass assignment（Laravel 13 的 $guarded 语义），走
        // firstOrNew(['user_id' => …]) 会抛 MassAssignmentException。
        $account = BotAccount::query()->where('user_id', $userId)->first();

        if ($account !== null) {
            return $this->update($account, $enabled, $persona, $taskConfig, $priority);
        }

        try {
            return $this->create($userId, $enabled, $persona, $taskConfig, $priority);
        } catch (UniqueConstraintViolationException $e) {
            // 并发首次注册：另一请求先插入了同一 user_id，改为更新那一行。
            $account = BotAccount::query()->where('user_id', $userId)->first();

            if ($account === null) {
                throw $e;
            }

            return $this->update($account, $enabled, $persona, $taskConfig, $priority);
        }
    }

    /**
     * 直接新建机器人账号（调用方已确认 user_id 不存在，省去一次 SELECT）。
     * 并发撞击唯一索引时由调用方捕获异常处理。
     */
    public function create(
        int $userId,
        bool $enabled,
        ?string $persona,
        ?array $taskConfig,
        ?int $priority = null,
    ): BotAccount {
        $account = new BotAccount();
        $this->applyAttributes($account, $userId, $enabled, $persona, $taskConfig, $priority);

        if ($this->saveIfDirty($account)) {
            $this->flush();
        }

        return $account;
    }

    /**
     * 更新已载入的账号（调用方已查过记录时直接传入，避免重复 SELECT）。
     */
    public function update(
        BotAccount $account,
        bool $enabled,
        ?string $persona,
        ?array $taskConfig,
        ?int $priority = null,
    ): BotAccount {
        $this->applyAttributes($account, (int) $account->user_id, $enabled, $persona, $taskConfig, $priority);

        if ($this->saveIfDirty($account)) {
            $this->flush();
        }

        return $account;
    }

    /**
     * 单独修改调度权重（面板/API 局部更新，不碰其他字段）。
     */
    public function setPriority(int $userId, int $priority): ?BotAccount
    {
        return $this->mutate($userId, static function (BotAccount $account) use ($priority): void {
            $account->priority = BotAccount::normalizeWeight($priority);
        });
    }

    /**
     * 单独修改启停状态（面板/API 局部更新，不碰其他字段）。
     */
    public function setEnabled(int $userId, bool $enabled): ?BotAccount
    {
        return $this->mutate($userId, static function (BotAccount $account) use ($enabled): void {
            $account->is_enabled = $enabled;
        });
    }

    /**
     * 单独修改人格文本（面板/API 局部更新，不碰其他字段）。
     */
    public function setPersona(int $userId, ?string $persona): ?BotAccount
    {
        return $this->mutate($userId, static function (BotAccount $account) use ($persona): void {
            $account->persona = $persona;
        });
    }

    /**
     * 按拖拽编排的结果保存该机器人启用的任务（顺序即 task_config 的键序）。
     *
     * 只改 task_config，不碰 is_enabled / persona：编排面板的三类操作
     * （拖拽分配、启停、人格编辑）因此互不干扰，也避免整表覆盖。
     *
     * @param array<int, array{key?: string, config?: mixed}> $tasks
     */
    public function saveAssignments(int $userId, array $tasks): ?BotAccount
    {
        $config = [];

        foreach ($tasks as $task) {
            $key = is_array($task) && is_string($task['key'] ?? null) ? $task['key'] : '';

            if ($key === '') {
                continue;
            }

            // 值为数组是契约（任务配置对象）；非数组一律归一为空对象，
            // 语义仍然是「键存在即启用」。
            $value = is_array($task) && is_array($task['config'] ?? null) ? $task['config'] : [];

            $config[$key] = $value;
        }

        return $this->mutate($userId, static function (BotAccount $account) use ($config): void {
            // 空对象序列化为 [] 会丢失「对象」语义，统一存 null 表示「未启用任何任务」。
            $account->task_config = $config === [] ? null : $config;
        });
    }

    /**
     * 逐属性赋值（不用 mass assignment：Flarum 模型默认 $guarded）。
     */
    private function applyAttributes(
        BotAccount $account,
        int $userId,
        bool $enabled,
        ?string $persona,
        ?array $taskConfig,
        ?int $priority,
    ): void {
        $account->user_id = $userId;
        $account->is_enabled = $enabled;
        $account->persona = $persona;
        // 空任务集统一存 null：避免 JSON 列写成 []（数组语义）而不是 {}（对象语义）。
        $account->task_config = $taskConfig === [] ? null : $taskConfig;

        if ($priority !== null) {
            $account->priority = BotAccount::normalizeWeight($priority);
        } elseif ($account->priority === null) {
            $account->priority = BotAccount::WEIGHT_DEFAULT;
        }
    }

    /**
     * 局部更新：找到账号后仅执行 $apply 再保存，未变化不写库。
     *
     * @param callable(BotAccount): void $apply
     */
    private function mutate(int $userId, callable $apply): ?BotAccount
    {
        $account = BotAccount::query()->where('user_id', $userId)->first();

        if ($account === null) {
            return null;
        }

        $apply($account);

        if ($this->saveIfDirty($account)) {
            $this->flush();
        }

        return $account;
    }

    /**
     * 只在属性确实变化时落 UPDATE：重复保存相同编排/权重不产生无谓写库。
     */
    private function saveIfDirty(BotAccount $account): bool
    {
        if ($account->exists && ! $account->isDirty()) {
            return false;
        }

        $account->save();

        return true;
    }
}
