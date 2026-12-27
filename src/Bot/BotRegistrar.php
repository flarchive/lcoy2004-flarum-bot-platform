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
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * 机器人账号的注册与注销（唯一入口）。
 *
 * 此前面板（PanelActionController）与账号 API（AccountsController）各自
 * 实现了一套注册逻辑，防线不一致：API 端点既不拒绝管理员账号，也不
 * 自动入组。收敛到这里后，任何入口注册的机器人都经过同一防线：
 *
 *   - 必须是已存在的普通用户（管理员账号一律拒绝——管理员绕过全部
 *     策略，会让能力检查形同虚设）；
 *   - 不允许重复注册；
 *   - 注册即自动加入 Bot 分组，注销即退组（避免残留分组权限）。
 */
class BotRegistrar
{
    /** @var (\Closure(User): void)|null */
    private readonly ?\Closure $acceptPolicies;

    /**
     * @param (callable(User): void)|null $acceptPolicies
     *        注册时同步站点强制条款（如 FoF Terms）。机器人无法在前台点击
     *        同意，未接受强制条款的账号会被降权为访客，Bots 分组权限失效。
     */
    public function __construct(
        private readonly BotAccountService $bots,
        private readonly BotGroupService $groups,
        ?callable $acceptPolicies = null,
    ) {
        $this->acceptPolicies = $acceptPolicies === null ? null : \Closure::fromCallable($acceptPolicies);
    }

    /**
     * 注册一个机器人账号。
     *
     * 初始字段与写入同事务完成：账号 API 可在注册时直接带入启停/人格/
     * 任务配置/权重，避免“先注册再更新”的二次写库与半成品窗口。
     *
     * @param int|null $priority 调度权重 1..100；null 使用默认值
     *
     * @return array{0: BotAccount|null, 1: string|null}
     *         成功返回 [账号, null]；失败返回 [null, 可读原因]。
     */
    public function register(
        int $userId,
        bool $enabled = true,
        ?string $persona = null,
        ?array $taskConfig = null,
        ?int $priority = null,
    ): array {
        if ($userId <= 0) {
            return [null, '请填写有效的用户 ID。'];
        }

        $user = User::find($userId);

        if ($user === null) {
            return [null, sprintf('用户 #%d 不存在。', $userId)];
        }

        // 机器人绝不应是管理员：管理员绕过所有 Gate/Policy。
        if ($user->isAdmin()) {
            return [null, '管理员账号不能注册为机器人（会绕过全部授权检查）。'];
        }

        if (BotAccount::query()->where('user_id', $userId)->exists()) {
            return [null, sprintf('用户 #%d 已经是机器人账号。', $userId)];
        }

        // 账号记录与入组必须同成同败：避免留下「已接管但不在 Bots 分组、
        // 权限检查全部失败」的半成品账号。并发双击注册由唯一索引兜底，
        // 撞约束时整体回滚并返回同一可读错误。
        $connection = BotAccount::query()->getConnection();

        try {
            return $connection->transaction(function () use ($userId, $user, $enabled, $persona, $taskConfig, $priority): array {
                // 上面已确认账号不存在，直接走 create 省去 upsert 的重复 SELECT。
                $account = $this->bots->create($userId, $enabled, $persona, $taskConfig, $priority);

                // 全自动：新机器人立即加入 Bot 分组，管理员只需按任务要求授权一次。
                $this->groups->addUser($userId);

                if ($this->acceptPolicies !== null) {
                    ($this->acceptPolicies)($user);
                }

                // 复用已加载的用户，调用方（如面板返回 username）无需再查一次 users。
                $account->setRelation('user', $user);

                return [$account, null];
            });
        } catch (UniqueConstraintViolationException) {
            return [null, sprintf('用户 #%d 已经是机器人账号。', $userId)];
        }
    }

    /**
     * 注销一个机器人账号：删除接管声明并退出 Bot 分组。
     *
     * @return string|null 成功返回 null；账号不存在时返回可读原因。
     */
    public function deregister(int $userId): ?string
    {
        // 删账号与退组同成同败：避免留下“已不是机器人却仍在 Bots 分组”。
        return BotAccount::query()->getConnection()->transaction(function () use ($userId): ?string {
            $account = BotAccount::query()->where('user_id', $userId)->first();

            if ($account === null) {
                return sprintf('用户 #%d 不是已注册的机器人账号。', $userId);
            }

            $account->delete();

            // 与注册对称：退组避免“已不是机器人却仍具备机器人能力”。
            $this->groups->removeUser($userId);
            $this->bots->flush();

            return null;
        });
    }
}
