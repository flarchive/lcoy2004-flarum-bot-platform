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

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Terms\Repositories\PolicyRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * FoF Terms 强制条款自动接受。
 *
 * FoF Terms 的权限处理器会把未接受强制条款的账号暂时降权为访客组，
 * 机器人所在分组的权限因此在鉴权时全部失效。机器人无法在前台点击同意，
 * 这里统一负责让所有机器人在任何时刻都保持「已接受现行强制条款」：
 *
 *  - 注册机器人时：acceptFor() 立即写入接受记录；
 *  - 站点启动时：reconcileIfNeeded() 仅首次（尚无同步标记）补偿存量机器人，
 *    之后启动零查询快速返回；
 *  - 条款新增/更新时：监听 Policy 模型事件后全量刷新并更新同步标记；
 *  - 机器人执行任务/动作时：ensureFor() 在执行前轻量自愈（防记录丢失/缓存滞后）。
 *
 * fof/terms 未安装或未启用时所有方法安全空转。
 */
class BotPolicyAcceptance
{
    /** 已完成补偿的同步标记（值为最近一次条款指纹）：存在即表示启动阶段无需再扫描。 */
    public const SYNC_SETTING = 'lcoy-bot-platform.terms.synced';

    public function __construct(
        private readonly ?PolicyRepository $policies = null,
        private readonly ?SettingsRepositoryInterface $settings = null,
        private readonly ?LoggerInterface $log = null,
    ) {
    }

    /**
     * 接受全部强制条款（注册机器人时调用，确保一定有当前接受记录）。
     */
    public function acceptFor(User $user): void
    {
        if ($this->policies === null) {
            return;
        }

        foreach ($this->mandatoryFrom($this->allPolicies()) as $policy) {
            $this->policies->accept($user, $policy);
        }
    }

    /**
     * 按需自愈：只为缺失、未接受或已过期的强制条款补接受记录。
     *
     * 不能每次执行都无条件写入：任务执行是热路径，已满足时只读一次
     * pivot 表；失败只记日志，不阻断任务本身（后续鉴权仍走原生授权）。
     */
    public function ensureFor(User $user, bool $knownBot = false): void
    {
        if ($this->policies === null) {
            return;
        }

        try {
            // 只对已注册的机器人账号自愈，避免误改普通用户（如共享 BotAction 的非机器人 actor）。
            // 调用方（BotAccountService::resolveActor）已查过账号时可传 $knownBot = true 省一次查询。
            // 先判账号再读条款：普通用户走这里时连条款缓存都不用碰。
            if (! $knownBot && ! BotAccount::query()->where('user_id', (int) $user->id)->exists()) {
                return;
            }

            $mandatory = $this->mandatoryFrom($this->allPolicies());

            if ($mandatory === []) {
                return;
            }

            $userId = (int) $user->id;
            $rows = $this->pivotRows([$userId]);
            $accepted = false;

            foreach ($mandatory as $policy) {
                if ($this->isSatisfied($rows[$this->rowKey($userId, (int) $policy->id)] ?? null, $policy)) {
                    continue;
                }

                $this->policies->accept($user, $policy);
                $accepted = true;
            }

            if ($accepted) {
                // 清掉可能已加载的旧条款关联，后续 FoF Terms 权限检查重新读库。
                $user->unsetRelation('fofTermsPolicies');
            }
        } catch (Throwable $e) {
            $this->warn(sprintf('为机器人 #%d 自愈强制条款接受记录失败：%s', (int) $user->id, $e->getMessage()));
        }
    }

    /**
     * 启动阶段首次补偿：已有同步标记时零查询返回，避免每个 HTTP 请求都读条款缓存。
     *
     * 之后条款变更由 PolicySaved 监听器主动全量刷新；接受记录缺失则由
     * ensureFor() 在机器人执行前自愈，因此启动阶段不需要重复校验指纹。
     */
    public function reconcileIfNeeded(): void
    {
        if ($this->policies === null) {
            return;
        }

        if ($this->settings !== null && $this->settings->get(self::SYNC_SETTING) !== null) {
            return;
        }

        try {
            $policies = $this->allPolicies();
            $this->reconcileMandatory($this->mandatoryFrom($policies));
            $this->settings?->set(self::SYNC_SETTING, $this->fingerprintFrom($policies));
        } catch (Throwable $e) {
            $this->warn(sprintf('检查机器人强制条款状态失败：%s', $e->getMessage()));
        }
    }

    /**
     * FoF Terms 条款新增/更新后的处理：清缓存、重读条款并全量补偿。
     *
     * 模型 saved 事件发生在 PolicyRepository 自身清缓存之前，这里必须
     * 先清一次缓存，避免用旧条款集合计算接受状态。
     */
    public function handlePolicyChanged(): void
    {
        if ($this->policies === null) {
            return;
        }

        try {
            $this->policies->clearCache();
            $policies = $this->allPolicies();
            $this->reconcileMandatory($this->mandatoryFrom($policies));
            $this->settings?->set(self::SYNC_SETTING, $this->fingerprintFrom($policies));
        } catch (Throwable $e) {
            $this->warn(sprintf('响应强制条款变更失败：%s', $e->getMessage()));
        }
    }

    /**
     * 为给定强制条款集合补偿全部存量机器人（调用方传入同一次读取的快照）。
     *
     * @param array<int, object> $mandatory
     */
    private function reconcileMandatory(array $mandatory): int
    {
        if ($this->policies === null || $mandatory === []) {
            return 0;
        }

        $userIds = BotAccount::query()
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($userIds === []) {
            return 0;
        }

        $rows = $this->pivotRows($userIds);
        $users = User::query()
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        $accepted = 0;

        foreach ($userIds as $userId) {
            $user = $users->get($userId);

            if (! $user instanceof User) {
                continue;
            }

            foreach ($mandatory as $policy) {
                if ($this->isSatisfied($rows[$this->rowKey($userId, (int) $policy->id)] ?? null, $policy)) {
                    continue;
                }

                $this->policies->accept($user, $policy);
                $accepted++;
            }
        }

        return $accepted;
    }

    /**
     * 一次读取全部条款（FoF Terms 自带永久缓存，但避免同一次操作重复访问缓存）。
     *
     * @return array<int, object>
     */
    private function allPolicies(): array
    {
        if ($this->policies === null) {
            return [];
        }

        $policies = [];

        foreach ($this->policies->all() as $policy) {
            $policies[] = $policy;
        }

        return $policies;
    }

    /**
     * @param array<int, object> $policies
     * @return array<int, object>
     */
    private function mandatoryFrom(array $policies): array
    {
        return array_values(array_filter(
            $policies,
            static fn (object $policy): bool => ! $policy->optional,
        ));
    }

    /**
     * 一次查询取回若干机器人的全部条款接受记录，按 user_id:policy_id 建索引。
     *
     * @param array<int, int> $userIds
     * @return array<string, object>
     */
    private function pivotRows(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $rows = BotAccount::query()
            ->getConnection()
            ->table('fof_terms_policy_user')
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'policy_id', 'accepted_at', 'is_accepted']);

        $indexed = [];

        foreach ($rows as $row) {
            $indexed[$this->rowKey((int) $row->user_id, (int) $row->policy_id)] = $row;
        }

        return $indexed;
    }

    /**
     * 某条接受记录是否已经满足当前条款版本。
     */
    private function isSatisfied(?object $row, object $policy): bool
    {
        if ($row === null || (int) $row->is_accepted !== 1 || $row->accepted_at === null) {
            return false;
        }

        $updatedAt = $policy->terms_updated_at ?? null;

        if ($updatedAt === null) {
            return true;
        }

        $acceptedAt = Carbon::parse($row->accepted_at);
        $updatedAt = $updatedAt instanceof \DateTimeInterface
            ? Carbon::instance($updatedAt)
            : Carbon::parse($updatedAt);

        return $updatedAt->lte($acceptedAt);
    }

    /**
     * 条款集合指纹：记录上次同步时的条款版本（条款 ID/是否可选/更新时间）。
     *
     * @param array<int, object> $policies
     */
    private function fingerprintFrom(array $policies): string
    {
        $parts = [];

        foreach ($policies as $policy) {
            $updatedAt = $policy->terms_updated_at ?? null;

            if ($updatedAt instanceof \DateTimeInterface) {
                $updatedAt = $updatedAt->format('c');
            }

            $parts[] = [
                (int) $policy->id,
                (bool) $policy->optional,
                $updatedAt === null ? null : (string) $updatedAt,
            ];
        }

        return hash('sha256', (string) json_encode($parts));
    }

    private function rowKey(int $userId, int $policyId): string
    {
        return $userId.':'.$policyId;
    }

    private function warn(string $message): void
    {
        $this->log?->warning('[bot-platform] '.$message);
    }
}
