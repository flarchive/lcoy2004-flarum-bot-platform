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
 * 内容、可见性、讨论状态与点赞动作。
 *
 * @mixin \Lcoy\BotPlatform\Action\BotAction
 */
trait ManagesContent
{
    /**
     * 回复讨论。返回新建 post 资源。
     */
    public function reply(User $actor, int $discussionId, string $content): array
    {
        return $this->request($actor, 'POST', '/posts', [
            'data' => [
                'type' => 'posts',
                'attributes' => ['content' => $content],
                'relationships' => [
                    'discussion' => [
                        'data' => ['type' => 'discussions', 'id' => (string) $discussionId],
                    ],
                ],
            ],
        ]);
    }

    /**
     * 发起新讨论（首帖即 $content）。返回新建 discussion 资源。
     *
     * 依赖 flarum/tags 的站点通常对标签有数量要求（例如至少一个主标签 +
     * 一个副标签）。传入 $tagIds 即可在创建时带标签，避免“先发帖再打标签”
     * 被标签数量校验拦截。
     *
     * @param array $attributes 额外属性（标签请用 $tagIds，不要塞进这里）
     * @param array<int, int|string> $tagIds 标签 ID 或 slug
     */
    public function startDiscussion(
        User $actor,
        string $title,
        string $content,
        array $attributes = [],
        array $tagIds = [],
    ): array {
        $data = [
            'type' => 'discussions',
            'attributes' => ['title' => $title, 'content' => $content] + $attributes,
        ];

        if ($tagIds !== []) {
            $data['relationships'] = [
                'tags' => ['data' => $this->tagIdentifiers($actor, $tagIds)],
            ];
        }

        return $this->request($actor, 'POST', '/discussions', ['data' => $data]);
    }

    /**
     * 编辑帖子内容（需要 edit 权限；会触发 Revised 事件与编辑记录）。
     */
    public function editPost(User $actor, int $postId, string $content): array
    {
        return $this->update($actor, 'posts', $postId, ['content' => $content]);
    }

    /**
     * 编辑讨论的正文（= 首帖内容，对应"修改文章"场景）。
     *
     * 内部先经 GET /discussions/{id}?include=firstPost 定位首帖，
     * 再对它执行 editPost：机器人需要同时拥有「查看该讨论」与
     * 「编辑首帖」权限，缺一即失败并给出可读原因。
     *
     * @throws BotActionFailed 讨论不存在、不可见或无编辑权限时抛出
     */
    public function editDiscussionContent(User $actor, int $discussionId, string $content): array
    {
        $discussion = $this->findDiscussion($actor, $discussionId, ['firstPost']);

        $firstPostId = $discussion === null
            ? 0
            : (int) ($discussion['relationships']['firstPost']['data']['id'] ?? 0);

        if ($firstPostId === 0) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法编辑讨论 #%d：讨论不存在、不可见或没有首帖。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        return $this->editPost($actor, $firstPostId, $content);
    }

    /**
     * 删除讨论（需要 delete 权限；连同全部帖子一起删除，不可恢复）。
     */
    public function deleteDiscussion(User $actor, int $discussionId): array
    {
        return $this->request($actor, 'DELETE', '/discussions/'.$discussionId);
    }

    /**
     * 删除帖子（需要 delete 权限）。
     */
    public function deletePost(User $actor, int $postId): array
    {
        return $this->request($actor, 'DELETE', '/posts/'.$postId);
    }

    /**
     * 隐藏 / 恢复帖子（需要 hide 权限）。
     */
    public function hidePost(User $actor, int $postId, bool $hidden = true): array
    {
        return $this->update($actor, 'posts', $postId, ['isHidden' => $hidden]);
    }

    /**
     * 隐藏 / 恢复讨论。
     */
    public function hideDiscussion(User $actor, int $discussionId, bool $hidden = true): array
    {
        return $this->update($actor, 'discussions', $discussionId, ['isHidden' => $hidden]);
    }

    /**
     * 修改讨论标题（走 rename()，会派发 Renamed 事件并生成事件帖）。
     */
    public function renameDiscussion(User $actor, int $discussionId, string $title): array
    {
        return $this->update($actor, 'discussions', $discussionId, ['title' => $title]);
    }

    /**
     * 锁定 / 解锁讨论（依赖 flarum/lock；会生成锁定事件帖）。
     */
    public function lockDiscussion(User $actor, int $discussionId, bool $locked = true): array
    {
        return $this->update($actor, 'discussions', $discussionId, ['isLocked' => $locked]);
    }

    /**
     * 置顶 / 取消置顶（依赖 flarum/sticky）。
     */
    public function stickDiscussion(User $actor, int $discussionId, bool $sticky = true): array
    {
        return $this->update($actor, 'discussions', $discussionId, ['isSticky' => $sticky]);
    }

    /**
     * 点赞 / 取消点赞（依赖 flarum/likes）。
     *
     * likes 没有独立端点：它在 Post 资源上暴露 write-only 的 `isLiked`。
     */
    public function likePost(User $actor, int $postId, bool $liked = true): array
    {
        return $this->update($actor, 'posts', $postId, ['isLiked' => $liked]);
    }
}
