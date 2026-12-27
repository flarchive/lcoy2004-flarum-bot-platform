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
 * 私信动作（依赖 flarum/messages）。
 *
 * @mixin \Lcoy\BotPlatform\Action\BotAction
 */
trait ManagesDialogs
{
    /**
     * 给单个用户发私信（一对一会话）。
     *
     * 两人之间已有直接会话时，flarum/messages 会复用该会话继续发消息
     * （不会重复开第二条会话），与前端撰写私信的行为一致。
     *
     * 权限：机器人须具备「发私信」权限（分组权限 `dialog.sendMessage`），
     * 且不能发给关闭了新会话的用户（除非机器人另有
     * `dialog.messageUsersWithoutPermission` 权限）。
     */
    public function sendDirectMessage(User $actor, int $userId, string $content): array
    {
        if ($userId <= 0) {
            throw new BotActionFailed('收件用户 ID 必须是正整数。');
        }

        if ($userId === (int) $actor->id) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」不能给自己发私信。',
                $this->actorLabel($actor),
            ));
        }

        return $this->createDialogMessage($actor, $content, [$userId]);
    }

    /**
     * 发起群聊会话（多个用户，可附带用户组）。
     *
     * 与单聊不同：**每次调用都会新建一个群聊**，即使成员完全相同（群聊
     * 是「关于某件事」的，同一批人可以有多个）。要续聊请用
     * {@see sendDialogMessage()} 传入已获得的会话 ID。
     *
     * 投递给用户组（$groupIds）还需站点开启用户组投递，且机器人具备
     * `dialog.messageGroups` 权限；按用户投递则只需 `dialog.sendMessage`。
     *
     * @param array<int, int|string> $userIds 收件用户 ID（机器人自己的 ID 会被自动忽略）
     * @param array<int, int|string> $groupIds 收件用户组 ID
     */
    public function startDialog(User $actor, array $userIds, string $content, array $groupIds = []): array
    {
        $users = $this->normalizeRecipientIds($userIds, (int) $actor->id);
        $groups = $this->normalizeRecipientIds($groupIds, 0);

        if ($users === [] && $groups === []) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法发起会话：至少需要一个有效的收件用户 ID（不能是机器人自己）或用户组 ID。',
                $this->actorLabel($actor),
            ));
        }

        return $this->createDialogMessage($actor, $content, $users, $groups);
    }

    /**
     * 往已有会话里发一条消息。
     *
     * 机器人必须是该会话成员且有发言权限（`sendMessage` 策略走原生
     * DialogPolicy：成员身份 + 发言权限，缺一以 4xx 失败）。
     */
    public function sendDialogMessage(User $actor, int $dialogId, string $content): array
    {
        return $this->request($actor, 'POST', '/dialog-messages', [
            'data' => [
                'type' => 'dialog-messages',
                'attributes' => ['content' => $content],
                'relationships' => [
                    'dialog' => [
                        'data' => ['type' => 'dialogs', 'id' => (string) $dialogId],
                    ],
                ],
            ],
        ]);
    }

    /**
     * 机器人的会话列表（默认按最近消息排序，仅返回自己是成员的会话）。
     *
     * @param array<string, mixed> $queryParams 例如 ['page' => ['limit' => 20], 'include' => 'users,lastMessage']
     */
    public function listDialogs(User $actor, array $queryParams = []): array
    {
        return $this->get($actor, '/dialogs', $queryParams);
    }

    /**
     * 取单个会话资源；不存在或机器人不是成员时返回 null（404 归一）。
     *
     * 常用字段：`id`、`attributes.lastMessageId`（末尾消息 ID，配合
     * {@see dialogMessages()} 增量拉取）、`relationships.users`。
     *
     * @param array<int, string> $include 例如 ['users', 'lastMessage']
     */
    public function findDialog(User $actor, int $dialogId, array $include = []): ?array
    {
        return $this->findOne($actor, '/dialogs/'.$dialogId, $include);
    }

    /**
     * 某会话的消息列表（`filter[dialog]` 已由平台填好；默认最新在前）。
     *
     * 每条消息含 `attributes.number`（会话内序号，从 1 递增）与
     * `attributes.contentHtml`，可用于判断"有没有新消息"。
     *
     * @param array<string, mixed> $queryParams 例如 ['page' => ['limit' => 20]]
     */
    public function dialogMessages(User $actor, int $dialogId, array $queryParams = []): array
    {
        $filter = is_array($queryParams['filter'] ?? null) ? $queryParams['filter'] : [];
        $filter['dialog'] = $dialogId;
        $queryParams['filter'] = $filter;

        return $this->get($actor, '/dialog-messages', $queryParams);
    }

    /**
     * 把会话标记为已读（截止到最新一条消息）。
     *
     * 机器人处理完积压私信后调用，避免其账号长期挂着未读计数；
     * 重复调用幂等（只前移，不会回退）。
     */
    public function markDialogRead(User $actor, int $dialogId): array
    {
        $dialog = $this->findDialog($actor, $dialogId);

        if ($dialog === null) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法标记会话 #%d 为已读：会话不存在或机器人不是成员。',
                $this->actorLabel($actor),
                $dialogId,
            ));
        }

        // API 只在值大于 0 时真正写入并派发 ReadDialog；没有消息时是一次无害的空更新。
        $lastMessageId = (int) ($dialog['attributes']['lastMessageId'] ?? 0);

        return $this->update($actor, 'dialogs', $dialogId, ['lastReadMessageId' => $lastMessageId]);
    }

    /**
     * 发起一条新私信 / 新会话（POST /dialog-messages）。
     *
     * flarum/messages 的「新建会话」不走 /dialogs 而是走 /dialog-messages：
     * 把收件人放在 attributes.users / attributes.groups 上，由资源在
     * 创建消息的同一事务里建会话（单个用户时复用已有直接会话）。
     *
     * @param array<int, int> $userIds
     * @param array<int, int> $groupIds
     */
    private function createDialogMessage(User $actor, string $content, array $userIds, array $groupIds = []): array
    {
        $attributes = ['content' => $content];

        if ($userIds !== []) {
            $attributes['users'] = array_map(static fn (int $id): array => ['id' => $id], $userIds);
        }

        if ($groupIds !== []) {
            $attributes['groups'] = array_map(static fn (int $id): array => ['id' => $id], $groupIds);
        }

        return $this->request($actor, 'POST', '/dialog-messages', [
            'data' => [
                'type' => 'dialog-messages',
                'attributes' => $attributes,
            ],
        ]);
    }

    /**
     * 把混杂的收件人 ID 列表收敛为去重后的正整数，并剔除指定 ID（通常是机器人自己）。
     *
     * @param array<int, mixed> $ids
     * @return array<int, int>
     */
    private function normalizeRecipientIds(array $ids, int $exclude): array
    {
        $out = [];

        foreach ($ids as $id) {
            // 只接受整数或纯数字字符串；"12abc" 之类脏值忽略，不截断成别的用户。
            if (is_int($id)) {
                $n = $id;
            } elseif (is_string($id) && ctype_digit(trim($id))) {
                $n = (int) trim($id);
            } else {
                continue;
            }

            if ($n > 0 && $n !== $exclude) {
                $out[] = $n;
            }
        }

        return array_values(array_unique($out));
    }
}
