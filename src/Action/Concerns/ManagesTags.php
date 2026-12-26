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
 * 标签读写动作（依赖 flarum/tags）。
 *
 * @mixin \Lcoy\BotPlatform\Action\BotAction
 */
trait ManagesTags
{
    /**
     * 设置讨论的标签集合（**全量替换**，不是追加）。依赖 flarum/tags。
     *
     * 传入完整目标集合；若只想增删个别标签，用 addTags / removeTags。
     * 标签 ID 或 slug 均可；结果仍须满足站点的标签数量限制与权限
     * （例如至少一个主标签 + 一个副标签，除非有 bypassTagCounts）。
     *
     * @param array<int, int|string> $tagIds 标签 ID 或 slug
     */
    public function tagDiscussion(User $actor, int $discussionId, array $tagIds): array
    {
        return $this->update($actor, 'discussions', $discussionId, [], [
            'tags' => ['data' => $this->tagIdentifiers($actor, $tagIds)],
        ]);
    }

    /**
     * 给讨论追加标签（保留现有标签）。依赖 flarum/tags。
     *
     * @param array<int, int|string> $tagIds 标签 ID 或 slug
     */
    public function addTags(User $actor, int $discussionId, array $tagIds): array
    {
        $current = $this->discussionTagIds($actor, $discussionId);

        return $this->tagDiscussion($actor, $discussionId, array_merge(
            $current,
            $this->resolveTagIds($actor, $tagIds),
        ));
    }

    /**
     * 从讨论移除指定标签（保留其余标签）。依赖 flarum/tags。
     *
     * 传入当前未挂载的标签无副作用；若移除后不满足站点最少标签数，
     * API 会返回校验错误。
     *
     * @param array<int, int|string> $tagIds 标签 ID 或 slug
     */
    public function removeTags(User $actor, int $discussionId, array $tagIds): array
    {
        $current = $this->discussionTagIds($actor, $discussionId);
        $remove = $this->resolveTagIds($actor, $tagIds);

        return $this->tagDiscussion($actor, $discussionId, array_values(array_diff($current, $remove)));
    }

    /**
     * 读取讨论当前的标签资源列表（依赖 flarum/tags）。
     *
     * 讨论不存在或机器人不可见时返回 null；无标签返回 []。
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function discussionTags(User $actor, int $discussionId): ?array
    {
        $payload = $this->findPayload($actor, '/discussions/'.$discussionId, ['include' => 'tags']);

        if ($payload === null) {
            return null;
        }

        $ids = $this->relationshipIds($payload['data']['relationships']['tags'] ?? null, 'tags');

        $byId = [];

        foreach ($payload['included'] ?? [] as $row) {
            if (is_array($row) && ($row['type'] ?? '') === 'tags' && isset($row['id'])) {
                $byId[(string) $row['id']] = $row;
            }
        }

        $tags = [];

        foreach ($ids as $id) {
            $tags[] = $byId[$id] ?? ['type' => 'tags', 'id' => $id];
        }

        return $tags;
    }

    /**
     * 列出机器人可见的标签（依赖 flarum/tags）。
     *
     * @param array<string, mixed> $queryParams 例如 ['filter' => ['q' => '公告'], 'page' => ['limit' => 50]]
     */
    public function listTags(User $actor, array $queryParams = []): array
    {
        return $this->get($actor, '/tags', $queryParams);
    }

    /**
     * 按关键词搜索标签（依赖 flarum/tags）。
     *
     * @param int $limit 1-50，超出会被收敛
     */
    public function searchTags(User $actor, string $query, int $limit = 20): array
    {
        return $this->get($actor, '/tags', [
            'filter' => ['q' => $query],
            'page' => ['limit' => max(1, min(50, $limit))],
        ]);
    }

    /**
     * 取单个标签（ID 或 slug 均可）；不存在或不可见时返回 null。
     */
    public function findTag(User $actor, int|string $tag): ?array
    {
        return $this->findOne($actor, '/tags/'.rawurlencode((string) $tag));
    }

    /**
     * 按标签筛选讨论（依赖 flarum/tags）。
     *
     * @param string $tagSlug 标签 slug；多个用逗号分隔（OR），前缀 - 表示排除
     * @param array<string, mixed> $queryParams 其他查询参数（filter/page/sort）
     */
    public function discussionsByTag(User $actor, string $tagSlug, array $queryParams = []): array
    {
        // 合并而非覆盖调用方传入的 filter（如 filter[q]），并防非数组脏值。
        $filter = is_array($queryParams['filter'] ?? null) ? $queryParams['filter'] : [];
        $filter['tag'] = $tagSlug;

        return $this->get($actor, '/discussions', ['filter' => $filter] + $queryParams);
    }

    /**
     * 把标签 ID / slug 解析成 JSON:API 资源标识符列表。
     *
     * 纯数字按 ID 直接传递（存在性与权限交给 API 校验）；非数字先按
     * slug 查找，找不到时抛出可读错误。
     *
     * @param array<int, int|string> $tagIds
     * @return array<int, array{type: string, id: string}>
     */
    private function tagIdentifiers(User $actor, array $tagIds): array
    {
        return $this->recipientIdentifiers($this->resolveTagIds($actor, $tagIds), 'tags');
    }

    /**
     * @param array<int, int|string> $tagIds
     * @return array<int, string>
     */
    private function resolveTagIds(User $actor, array $tagIds): array
    {
        $ids = [];

        foreach ($tagIds as $tag) {
            $raw = trim((string) $tag);

            if ($raw === '') {
                continue;
            }

            if (ctype_digit($raw)) {
                $ids[] = $raw;

                continue;
            }

            $resolved = $this->findTag($actor, $raw);

            if ($resolved === null) {
                throw new BotActionFailed(sprintf(
                    '机器人「%s」找不到标签「%s」：标签不存在或不可见。',
                    $this->actorLabel($actor),
                    $raw,
                ));
            }

            $ids[] = (string) ($resolved['id'] ?? '');
        }

        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));

        return $ids;
    }

    /**
     * 读取讨论当前挂载的标签 ID 列表（用于 addTags / removeTags 计算目标集合）。
     *
     * @return array<int, string>
     */
    private function discussionTagIds(User $actor, int $discussionId): array
    {
        $payload = $this->findPayload($actor, '/discussions/'.$discussionId, ['include' => 'tags']);

        if ($payload === null) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法修改讨论 #%d 的标签：讨论不存在或不可见。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        $relationship = $payload['data']['relationships']['tags'] ?? null;

        if (! is_array($relationship) || ! array_key_exists('data', $relationship)) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」无法读取讨论 #%d 的当前标签：响应缺少 tags 关系（flarum/tags 未启用或不可用？）。',
                $this->actorLabel($actor),
                $discussionId,
            ));
        }

        return $this->relationshipIds($relationship, 'tags');
    }
}
