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

namespace Lcoy\BotPlatform\Action;

use Flarum\Api\Client;
use Flarum\User\User;
use Lcoy\BotPlatform\Action\Concerns\ManagesContent;
use Lcoy\BotPlatform\Action\Concerns\ManagesDialogs;
use Lcoy\BotPlatform\Action\Concerns\ManagesPrivateDiscussions;
use Lcoy\BotPlatform\Action\Concerns\ManagesTags;
use Lcoy\BotPlatform\Bot\BotPolicyAcceptance;
use Lcoy\BotPlatform\Contracts\ActionContext;
use Psr\Http\Message\ResponseInterface;

/**
 * 任务执行 API：以机器人账号身份执行论坛动作。
 *
 * 这是给**其他扩展**用的公共入口。所有动作都经由 Flarum 的
 * `Flarum\Api\Client` 发起内部 JSON:API 请求，并显式 `withActor($actor)`：
 *
 *  - 授权走原生 Gate/Policy（该 actor 无权即失败）；
 *  - 校验、事件（Posted/Started/Renamed/DiscussionWasLocked…）、格式化、
 *    通知、限流全部照常触发；
 *  - 不绕过任何 Flarum 机制。
 *
 * 覆盖范围（字段均已按 Flarum 2.1 源码核对）：
 *
 *  内容      reply / startDiscussion（支持带标签） / editPost /
 *            editDiscussionContent / deletePost / deleteDiscussion
 *            见 Concerns\ManagesContent
 *  可见性    hidePost / hideDiscussion
 *  讨论状态  renameDiscussion / lockDiscussion / stickDiscussion
 *  标签      tagDiscussion / addTags / removeTags / discussionTags /
 *            listTags / searchTags / findTag / discussionsByTag
 *            （依赖 flarum/tags；未启用时调用会以 4xx 失败）
 *            见 Concerns\ManagesTags
 *  互动      likePost（依赖 flarum/likes；未启用时调用会以 4xx 失败）
 *  私信      sendDirectMessage / startDialog / sendDialogMessage /
 *            listDialogs / findDialog / dialogMessages / markDialogRead
 *            （依赖 flarum/messages；未启用时调用会以 4xx 失败）
 *            见 Concerns\ManagesDialogs
 *  私密讨论  startPrivateDiscussion / privateDiscussions / discussionRecipients /
 *            addPrivateRecipients / removePrivateRecipients / makeDiscussionPublic
 *            （依赖 fof/byobu；未启用时调用会以 4xx 失败）
 *            见 Concerns\ManagesPrivateDiscussions
 *  查询      get / findDiscussion / findPost / recentDiscussions /
 *            discussionPosts / findUser / searchUsers
 *  扩展动作  action（调用内置/第三方 BotActionHandler，见 Contracts 与 Extend\BotActions）
 *  兜底      request（任意 JSON:API 端点）
 */
class BotAction
{
    use ManagesContent;
    use ManagesDialogs;
    use ManagesPrivateDiscussions;
    use ManagesTags;

    private ?BotPolicyAcceptance $terms = null;

    /** @var array<int, true> 本实例已自愈过条款的 actor，避免每次 API 调用重复查询 */
    private array $termsChecked = [];

    public function __construct(
        private readonly Client $client,
        private readonly BotActionRegistry $actions,
        ?BotPolicyAcceptance $terms = null,
    ) {
        $this->terms = $terms;
    }

    // -- 查询 ---------------------------------------------------------------

    /**
     * 以机器人可见范围读取任意 JSON:API 资源。
     */
    public function get(User $actor, string $path, array $queryParams = []): array
    {
        $path = '/'.ltrim($path, '/');
        $payload = $this->send($actor, 'GET', $path, $queryParams, [], '读取 '.$path);

        if (! empty($payload['errors'])) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」读取 %s 失败：%s',
                $this->actorLabel($actor),
                $path,
                $this->describeErrors($payload['errors']),
            ));
        }

        return $payload;
    }

    /**
     * 取单个讨论；不存在或不可见时返回 null。
     *
     * @param array<int, string> $include 例如 ['user', 'tags']
     */
    public function findDiscussion(User $actor, int $discussionId, array $include = []): ?array
    {
        return $this->findOne($actor, '/discussions/'.$discussionId, $include);
    }

    /**
     * 取单个帖子；不存在或不可见时返回 null。
     *
     * @param array<int, string> $include 例如 ['user', 'discussion']
     */
    public function findPost(User $actor, int $postId, array $include = []): ?array
    {
        return $this->findOne($actor, '/posts/'.$postId, $include);
    }

    /**
     * 讨论列表（默认按最近回复排序）。
     *
     * @param array<string, mixed> $queryParams 例如 ['filter' => ['q' => '关键词'], 'page' => ['limit' => 10]]
     */
    public function recentDiscussions(User $actor, array $queryParams = []): array
    {
        return $this->get($actor, '/discussions', $queryParams);
    }

    /**
     * 某讨论下的帖子列表。
     */
    public function discussionPosts(User $actor, int $discussionId, array $queryParams = []): array
    {
        // 合并而非覆盖调用方传入的 filter（如 filter[near]、filter[q]）。
        $filter = is_array($queryParams['filter'] ?? null) ? $queryParams['filter'] : [];
        $filter['discussion'] = $discussionId;

        return $this->get($actor, '/posts', ['filter' => $filter] + $queryParams);
    }

    /**
     * 取单个用户（机器人可见范围内的公开字段；不可见返回 null）。
     *
     * 典型用途：迎新、@提及、按 ID 核对发帖人。
     */
    public function findUser(User $actor, int $userId): ?array
    {
        return $this->findOne($actor, '/users/'.$userId);
    }

    /**
     * 按关键词搜索用户（需要 searchUsers 权限，即「查看用户列表」）。
     *
     * @param int $limit 1-50，超出会被收敛
     */
    public function searchUsers(User $actor, string $query, int $limit = 10): array
    {
        return $this->get($actor, '/users', [
            'filter' => ['q' => $query],
            'page' => ['limit' => max(1, min(50, $limit))],
        ]);
    }

    // -- 扩展动作 -----------------------------------------------------------

    /**
     * 调用任意已注册的扩展动作（由 Extend\BotActions / BotActionHandler 提供）。
     *
     * 既包括平台内置 Provider（低优先级），也包括第三方扩展注册的动作；
     * 输入会按 describe()['input'] 校验并填充默认值，权限/审计规则统一。
     *
     * @param array<string, mixed> $input
     * @param ActionContext|null $context 任务内建议传 ActionContext::fromTaskContext($actor, $context)
     *
     * @throws BotActionFailed 未知动作、输入校验失败或动作执行失败
     * @throws \Lcoy\BotPlatform\Capability\CapabilityDenied 机器人缺少动作声明的能力
     */
    public function action(User $actor, string $name, array $input = [], ?ActionContext $context = null): mixed
    {
        $this->ensureTerms($actor);

        return $this->actions->call($actor, $name, $input, $context);
    }

    // -- 兜底 ---------------------------------------------------------------

    /**
     * 以机器人身份调用任意 JSON:API 端点。
     *
     * @param string $method GET / POST / PATCH / DELETE
     * @param string $path 例如 '/posts'、'/discussions/1'
     * @param array $body JSON:API 文档（data / attributes / relationships）
     *
     * @throws BotActionFailed 失败时抛出，消息可直接展示给管理员
     */
    public function request(User $actor, string $method, string $path, array $body = []): array
    {
        $method = strtoupper($method);
        $path = '/'.ltrim($path, '/');
        $action = sprintf('执行 %s %s', $method, $path);
        $payload = $this->send($actor, $method, $path, [], $body, $action);

        // 内部 API 对授权/校验失败会**返回** JSON:API errors，而不是抛异常。
        // 不转成异常的话任务会被标记为成功——明明是 403，运行记录却是绿的。
        if (! empty($payload['errors'])) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」%s 被拒绝：%s',
                $this->actorLabel($actor),
                $action,
                $this->describeErrors($payload['errors']),
            ));
        }

        return $payload;
    }

    /**
     * PATCH 一个资源：只提交 type/id 与给定属性/关系。
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     */
    private function update(User $actor, string $type, int $id, array $attributes = [], array $relationships = []): array
    {
        $data = ['type' => $type, 'id' => (string) $id];

        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }

        if ($relationships !== []) {
            $data['relationships'] = $relationships;
        }

        return $this->request($actor, 'PATCH', '/'.$type.'/'.$id, ['data' => $data]);
    }

    // -- 内部辅助 -----------------------------------------------------------

    /**
     * 读取单个资源；404 归一为 null，其余错误照常抛出。
     *
     * @param array<int, string> $include
     */
    private function findOne(User $actor, string $path, array $include = []): ?array
    {
        $params = $include === [] ? [] : ['include' => implode(',', $include)];

        $payload = $this->findPayload($actor, $path, $params);

        return $payload['data'] ?? null;
    }

    /**
     * 读取单个资源的完整 JSON:API 文档（data + included）；404 归一为 null。
     *
     * 404 判定依据 JSON:API error 的 status 字段（而不是错误文本），
     * 错误文案变化不会影响语义。
     *
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>|null
     */
    private function findPayload(User $actor, string $path, array $queryParams = []): ?array
    {
        $path = '/'.ltrim($path, '/');
        $payload = $this->send($actor, 'GET', $path, $queryParams, [], '读取 '.$path);

        if (! empty($payload['errors'])) {
            if ($this->firstErrorStatus($payload['errors']) === 404) {
                return null;
            }

            throw new BotActionFailed(sprintf(
                '机器人「%s」读取 %s 被拒绝：%s',
                $this->actorLabel($actor),
                $path,
                $this->describeErrors($payload['errors']),
            ));
        }

        return $payload;
    }

    /**
     * 以机器人身份发一次内部请求并解码 JSON:API 响应；不解释 errors。
     *
     * 传输异常与「HTTP 失败但无 JSON:API 错误体」统一转成 BotActionFailed，
     * 调用方只需要处理一种异常。GET 不发送请求体，其余方法携带 JSON:API 文档。
     *
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $body
     * @param string $action 错误消息里的动作描述（如「执行 POST /posts」「读取 /discussions/1」）
     * @return array<string, mixed>
     */
    private function send(
        User $actor,
        string $method,
        string $path,
        array $queryParams,
        array $body,
        string $action,
    ): array {
        $this->ensureTerms($actor);

        try {
            $client = $this->client->withActor($this->cleanActor($actor));

            if ($queryParams !== []) {
                $client = $client->withQueryParams($queryParams);
            }

            if ($method !== 'GET') {
                $client = $client->withBody($body);
            }

            $response = $client->send($method, $path);
        } catch (\Throwable $e) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」%s 失败：%s',
                $this->actorLabel($actor),
                $action,
                $e->getMessage(),
            ), 0, $e);
        }

        $payload = $this->decode($response);
        $status = $response->getStatusCode();

        // 非 JSON:API 的失败响应（如 PHP 致命错误 HTML / 502 页面）没有 errors 字段，
        // 不能当作成功返回，也不能静默当作空结果/404。
        if ($status >= 400 && empty($payload['errors'])) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」%s 失败：HTTP %d（响应不是有效的 JSON:API 错误体）。',
                $this->actorLabel($actor),
                $action,
                $status,
            ));
        }

        return $payload;
    }

    /**
     * @param array<int, string> $ids
     * @return array<int, array{type: string, id: string}>
     */
    private function recipientIdentifiers(array $ids, string $type): array
    {
        return array_map(static fn (string $id): array => ['type' => $type, 'id' => $id], $ids);
    }

    /**
     * 从 JSON:API 关系对象中提取指定类型的资源 ID 列表。
     *
     * @return array<int, string>
     */
    private function relationshipIds(mixed $relationship, string $type): array
    {
        $ids = [];

        foreach ((array) ($relationship['data'] ?? []) as $row) {
            if (is_array($row) && ($row['type'] ?? '') === $type && isset($row['id'])) {
                $ids[] = (string) $row['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<int, array<string, mixed>> $errors
     */
    private function firstErrorStatus(array $errors): int
    {
        return (int) ($errors[0]['status'] ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        $raw = (string) $response->getBody();
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 公开动作/请求入口的条款自愈（非机器人普通用户调用时同样安全）。
     */
    private function ensureTerms(User $actor): void
    {
        if ($this->terms === null) {
            return;
        }

        $id = (int) $actor->id;

        if (isset($this->termsChecked[$id])) {
            return;
        }

        $this->termsChecked[$id] = true;
        $this->terms->ensureFor($actor);
    }

    /**
     * 错误消息里的机器人称呼：用户名优先，缺省回落 #ID。
     */
    private function actorLabel(User $actor): string
    {
        return (string) ($actor->username ?? ('#'.$actor->id));
    }

    /**
     * 每轮内部 API 请求使用的 actor 干净副本。
     *
     * 某些扩展会在序列化 User 时把计算字段写进模型属性（例如 fof/upload
     * 的 fof-upload-upload_count_*、其他扩展的 *_count）。若直接复用调用方
     * 的 actor 实例，这些脏属性会残留在实例上，并在同一 actor 参与的下一次
     * 保存操作里被当作数据库列写回（实测：Byōbu 创建仅含用户组的私密讨论
     * 时会把 actor 自动加入收件人并保存该模型 → 500 Unknown column）。
     *
     * 克隆一份并把当前属性视为原始值（syncOriginal）：请求内产生的计算
     * 字段不会进入 UPDATE，调用方拿到的 actor 也始终保持干净。
     */
    private function cleanActor(User $actor): User
    {
        $copy = clone $actor;
        $copy->syncOriginal();

        return $copy;
    }

    /**
     * 把 JSON:API 错误数组压成一行可读文本（进入运行记录的 error 列）。
     *
     * @param array<int, array<string, mixed>> $errors
     */
    private function describeErrors(array $errors): string
    {
        $parts = [];

        foreach ($errors as $error) {
            $status = (string) ($error['status'] ?? '');
            $detail = (string) ($error['detail'] ?? '');
            $title = (string) ($error['title'] ?? '');

            $message = $detail !== '' ? $detail : $title;
            $parts[] = trim(($status !== '' ? '['.$status.'] ' : '').$message);
        }

        return $parts === [] ? '未知错误' : implode('；', $parts);
    }
}
