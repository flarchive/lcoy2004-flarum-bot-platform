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

namespace Lcoy\BotPlatform\Action\Concerns;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotActionFailed;

/**
 * 私密讨论动作（依赖 fof/byobu）。
 *
 * @mixin \Lcoy\BotPlatform\Action\BotAction
 */
trait ManagesPrivateDiscussions
{
    /**
     * 发起私密讨论（仅收件人可见的讨论）。依赖 fof/byobu。
     *
     * Byōbu 会把机器人自动加入收件人，因此还必须至少有一个**其他**收件
     * 用户或用户组——只填自己也形不成私密讨论，这里直接拒绝。
     *
     * 与公开讨论的差异：
     *  - 不需要标签（不传 tags；Byōbu 在存在收件人时会跳过标签数量校验）；
     *  - 权限：收件用户需要 `discussion.startPrivateDiscussionWithUsers`，
     *    收件用户组需要 `discussion.startPrivateDiscussionWithGroups`；
     *    超过 2 个用户收件人还需 `discussion.addMoreThanTwoUserRecipients`；
     *    收件人屏蔽私密讨论时还需 `discussion.startPrivateDiscussionWithBlockers`；
     *  - 私密讨论由 Byōbu 自动跳过审核（is_approved 置真）。
     *
     * @param array<int, int|string> $userIds 收件用户 ID（机器人自己的 ID 会被忽略）
     * @param array<int, int|string> $groupIds 收件用户组 ID
     */
    public function startPrivateDiscussion(
        User $actor,
        string $title,
        string $content,
        array $userIds = [],
        array $groupIds = [],
    ): array {
        $users = $this->normalizeRecipientIds($userIds, (int) $actor->id);
        $groups = $this->normalizeRecipientIds($groupIds, 0);

        if ($users === [] && $groups === []) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法发起私密讨论：至少需要一个其他收件用户或用户组 ID（本人由 Byōbu 自动加入）。',
                $this->actorLabel($actor),
            ));
        }

        $relationships = [];

        if ($users !== []) {
            $relationships['recipientUsers'] = [
                'data' => $this->recipientIdentifiers(array_map('strval', $users), 'users'),
            ];
        }

        if ($groups !== []) {
            $relationships['recipientGroups'] = [
                'data' => $this->recipientIdentifiers(array_map('strval', $groups), 'groups'),
            ];
        }

        return $this->request($actor, 'POST', '/discussions', [
            'data' => [
                'type' => 'discussions',
                'attributes' => ['title' => $title, 'content' => $content],
                'relationships' => $relationships,
            ],
        ]);
    }

    /**
     * 机器人能看到的私密讨论列表（仅自己是收件人的那些，按最近回复排序）。
     *
     * 依赖 fof/byobu：使用其 `filter[private]`（PrivacyFilter），只返回
     * 机器人作为收件人（直接或经用户组）的私密讨论。
     *
     * @param array<string, mixed> $queryParams 例如 ['page' => ['limit' => 20], 'include' => 'recipientUsers,recipientGroups']
     */
    public function privateDiscussions(User $actor, array $queryParams = []): array
    {
        $filter = is_array($queryParams['filter'] ?? null) ? $queryParams['filter'] : [];
        // Byōbu 的 PrivacyFilter 只要 filter[private] 存在即生效，值仅作布尔信号。
        $filter['private'] = $filter['private'] ?? '1';
        $queryParams['filter'] = $filter;

        return $this->get($actor, '/discussions', $queryParams);
    }

    /**
     * 读取私密讨论的当前收件人（用户与用户组 ID 列表）。依赖 fof/byobu。
     *
     * 讨论不存在或机器人不可见返回 null；Byōbu 未启用时响应缺少收件人
     * 关系，抛出可读的 BotActionFailed。
     *
     * @return array{users: array<int, string>, groups: array<int, string>}|null
     */
    public function discussionRecipients(User $actor, int $discussionId): ?array
    {
        $payload = $this->findPayload($actor, '/discussions/'.$discussionId, [
            'include' => 'recipientUsers,recipientGroups',
        ]);

        if ($payload === null) {
            return null;
        }

        $relationships = $payload['data']['relationships'] ?? [];

        if (! array_key_exists('recipientUsers', $relationships) || ! array_key_exists('recipientGroups', $relationships)) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法读取讨论 #%d 的收件人：响应缺少 recipientUsers/recipientGroups 关系（fof/byobu 未启用或不可用？）。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        return [
            'users' => $this->relationshipIds($relationships['recipientUsers'], 'users'),
            'groups' => $this->relationshipIds($relationships['recipientGroups'], 'groups'),
        ];
    }

    /**
     * 往私密讨论追加收件人（保留现有收件人）。依赖 fof/byobu。
     *
     * 需要机器人具备 `discussion.editUserRecipients`（加用户）/
     * `discussion.editGroupRecipients`（加用户组）权限；改动会在讨论里
     * 生成一条「收件人已修改」的系统帖并通知新收件人。
     *
     * @param array<int, int|string> $userIds
     * @param array<int, int|string> $groupIds
     */
    public function addPrivateRecipients(User $actor, int $discussionId, array $userIds = [], array $groupIds = []): array
    {
        return $this->changePrivateRecipients($actor, $discussionId, $userIds, $groupIds, true);
    }

    /**
     * 从私密讨论移除收件人（保留其余收件人）。依赖 fof/byobu。
     *
     * 机器人可以移除自己（Byōbu 允许成员自主退出，无需额外权限）；移除
     * 他人需要 `discussion.editUserRecipients` / `discussion.editGroupRecipients`。
     * 若移除后不再有任何收件人，Byōbu 会按自身设置隐藏该讨论。
     *
     * @param array<int, int|string> $userIds
     * @param array<int, int|string> $groupIds
     */
    public function removePrivateRecipients(User $actor, int $discussionId, array $userIds = [], array $groupIds = []): array
    {
        return $this->changePrivateRecipients($actor, $discussionId, $userIds, $groupIds, false);
    }

    /**
     * 把私密讨论转为公开讨论（清空全部收件人）。依赖 fof/byobu。
     *
     * 站点需开启 `fof-byobu.makePublic` 设置，且机器人具备
     * `discussion.makePublic` 权限，否则以 4xx 失败。
     *
     * 讨论转为公开后按标签对所有人可见；若站点对标签有数量要求（如至少
     * 一个主标签），可传入 $tagIds 在转为公开的同时设置标签（与 Byōbu
     * 前端在标签扩展启用时的行为一致）。
     *
     * @param array<int, int|string> $tagIds 标签 ID 或 slug（可选，依赖 flarum/tags）
     */
    public function makeDiscussionPublic(User $actor, int $discussionId, array $tagIds = []): array
    {
        if ($this->findDiscussion($actor, $discussionId) === null) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法将讨论 #%d 转为公开：讨论不存在或机器人不可见。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        // Byōbu 的转为公开逻辑挂在收件人关系保存上：必须先提交（清空的）
        // recipientUsers / recipientGroups 关系，否则 PersistRecipients 会
        // 直接跳过，attributes.public 不生效。
        $relationships = [
            'recipientUsers' => ['data' => []],
            'recipientGroups' => ['data' => []],
        ];

        if ($tagIds !== []) {
            $relationships['tags'] = ['data' => $this->tagIdentifiers($actor, $tagIds)];
        }

        // attributes.public 的值必须是讨论 ID（Screener::makingPublic 的约定）。
        return $this->update($actor, 'discussions', $discussionId, ['public' => $discussionId], $relationships);
    }

    /**
     * 增删私密讨论收件人的共用实现：先读当前收件人，计算目标集合，
     * 只提交发生变化的那一侧关系（未提交的一侧 Byōbu 保持原样）。
     *
     * @param array<int, int|string> $userIds
     * @param array<int, int|string> $groupIds
     */
    private function changePrivateRecipients(
        User $actor,
        int $discussionId,
        array $userIds,
        array $groupIds,
        bool $add,
    ): array {
        $users = $this->normalizeRecipientIds($userIds, 0);
        $groups = $this->normalizeRecipientIds($groupIds, 0);

        if ($users === [] && $groups === []) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法修改讨论 #%d 的收件人：至少传入一个有效的用户或用户组 ID。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        $current = $this->discussionRecipients($actor, $discussionId);

        if ($current === null) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法修改讨论 #%d 的收件人：讨论不存在或机器人不可见。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        $relationships = [];

        if ($users !== []) {
            $relationships['recipientUsers'] = [
                'data' => $this->recipientIdentifiers($this->mergeIds($current['users'], $users, $add), 'users'),
            ];
        }

        if ($groups !== []) {
            $relationships['recipientGroups'] = [
                'data' => $this->recipientIdentifiers($this->mergeIds($current['groups'], $groups, $add), 'groups'),
            ];
        }

        return $this->update($actor, 'discussions', $discussionId, [], $relationships);
    }

    /**
     * 计算增删后的 ID 集合（保持去重后的字符串数组）。
     *
     * @param array<int, string> $current
     * @param array<int, int> $changes
     * @return array<int, string>
     */
    private function mergeIds(array $current, array $changes, bool $add): array
    {
        $change = array_map('strval', $changes);

        $result = $add
            ? array_merge($current, $change)
            : array_diff($current, $change);

        return array_values(array_unique($result));
    }
}
