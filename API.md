# Bot Platform API 参考

面向**扩展开发者**的完整调用手册：如何注册任务类型、如何以机器人身份执行论坛动作，以及如何通过管理 API 集成。

- 平台框架（安装、调度、状态机、并发模型）：见 [README.md](README.md)
- 本文覆盖：任务契约（`BotTaskType`）、执行 API（`BotAction` 41 个方法）、授权与错误处理、管理 API
- 适用：`lcoy/bot-platform` on Flarum 2.1+ / PHP 8.3+

**目录**

1. [快速开始](#1-快速开始)
2. [任务类型契约](#2-任务类型契约)
3. [BotAction 执行 API](#3-botaction-执行-api)
4. [授权与能力校验](#4-授权与能力校验)
5. [错误处理、重试与幂等](#5-错误处理重试与幂等)
6. [扩展自有事件接入](#6-扩展自有事件接入)
7. [管理 API](#7-管理-api)
8. [调试与验证](#8-调试与验证)

---

## 1. 快速开始

### 1.1 写一个任务类型

```php
// src/Task/DailySummaryTask.php
namespace Acme\Greeter\Task;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Task\AbstractBotTaskType;

final class DailySummaryTask extends AbstractBotTaskType
{
    public function __construct(private readonly BotAction $actions) {}

    public function getKey(): string { return 'acme-daily-summary'; }
    public function getLabel(): string { return '每日摘要'; }
    public function getRequiredCapabilities(): array { return ['discussion.start']; }
    public function getSchedule(): ?string { return '0 9 * * *'; }
    public function getConfigSchema(): array
    {
        return [
            'title' => ['type' => 'string', 'default' => '今日摘要', 'description' => '帖子标题'],
        ];
    }

    public function execute(array $context, User $actor): void
    {
        $title = (string) ($context['config']['title'] ?? '今日摘要');

        $this->actions->startDiscussion($actor, $title, '这是今天的内容……', [], ['notice']);
    }
}
```

### 1.2 注册到平台

记下你的扩展 `extend.php` 中：

```php
return [
    (new \Lcoy\BotPlatform\Extend\BotTaskTypes())
        ->add(\Acme\Greeter\Task\DailySummaryTask::class),
];
```

- 基于容器绑定 `lcoy.bot-platform.task-classes`，**与加载顺序无关**；bot-platform 未启用时也不会出错。
- 类由容器解析，支持构造函数注入。
- 未实现 `BotTaskType` 的类在注册时抛出异常。

### 1.3 启用并验证

1. 后台 → **机器人** → 编排面板，把任务拖到某个机器人账号；
2. `GET /api/bot-platform/tasks` 应出现你的任务（带 `source` 扩展信息）；
3. 面板点「运行」或调 `POST /api/bot-platform/run` 手动触发一次；
4. `GET /api/bot-platform/runs` 查看该次运行记录与 `error`。

---

## 2. 任务类型契约

接口 `Lcoy\BotPlatform\Task\BotTaskType`，推荐继承 `Lcoy\BotPlatform\Task\AbstractBotTaskType`（提供保守默认实现）。

### 2.1 生命周期

```
cron 触发   TickCommand → SchedulePlanner 组装 context（含 occurrence/config）
事件触发    事件监听器 → buildContext($event) 提取标量 + 平台信封
手动触发    ManualRunController 组装 context
    ↓
validateContext($context) → dedupeKey($context) → RunManager::claim() 占用 dedupe_key
    ↓
统一 BotDrainJob：按机器人权重领取 pending → 最多 concurrency 个子进程并发
    ↓
CapabilityGuard 以 $actor 逐项 User::can(getRequiredCapabilities())
    ↓
execute($context, $actor) —— 内部用 BotAction 走原生 JSON:API
```

### 2.2 方法契约

`*` = 通常必须实现；其余在 `AbstractBotTaskType` 有默认实现，可按需覆盖。

| 方法 | 说明 |
|---|---|
| `* getKey(): string` | 全局唯一 key（字母数字与连字符，1..100 字符；超长/空 key 会被注册表跳过并记日志）。进入 dedupe、运行记录与面板；启用后不要改 |
| `* getLabel(): string` | 显示名（面板 / API） |
| `* getRequiredCapabilities(): array` | 执行前需机器人具备的 Flarum ability 列表（传 `User::can` 的第一参数）。任一拒绝即 `failed`（不重试） |
| `* getSchedule(): ?string` | cron 表达式；纯事件任务返回 `null`。粒度不得粗于 tick 频率 |
| `* getConfigSchema(): array` | 每机器人配置的字段描述，驱动后台配置表单（§2.4） |
| `* execute(array $context, User $actor): void` | 实际动作。抛异常 = 本次尝试失败（可重试）；正常返回 = 成功 |
| `getEvents(): array` | 订阅的事件类名列表（`array<class-string>`），默认 `[]` |
| `buildContext(object $event): array` | 事件触发时提取**标量**上下文；只做属性读取，禁止重量级查询。默认 `[]` |
| `validateContext(array $context): ?string` | 入队前校验：返回 `null` 通过；返回可读字符串则不入队、不占用（记日志）。默认 `null` |
| `dedupeKey(array $context): string` | 触发实例的去重语义。默认 `"<key>\|<bot_user_id>\|<event 或 'event'>\|<target_id 或 0>"` |
| `capabilityArguments(string $ability, array $context): mixed` | 传给 `User::can($ability, $arg)` 的第二参数（如目标 `Discussion` 模型）。默认 `null` |
| `createJob(array $context): BotTaskJob` | 历史兼容；统一 Drain 直接从运行记录重建上下文，一般无需覆盖 |

关键约束：

- `buildContext()` 与 `validateContext()` 运行在 **HTTP 请求进程**（事件监听同步调用）：保持轻量，只读事件属性，禁止查库/发请求。
- `execute()` 必须以 `$actor` 为身份走 Flarum 原生授权与 API（用 `BotAction`）；**不得绕过 Gate 直接写库**。
- 上下文只能是标量或嵌套标量数组（`null` 允许，非有限浮点拒绝），对象/资源会被平台拒绝（`INVALID`）。

### 2.3 上下文信封

`execute()` 收到的 `$context` 含平台注入的信封字段：

| 字段 | 何时有 | 说明 |
|---|---|---|
| `task_key` | 总是 | 任务类型 key |
| `bot_user_id` | 总是 | 机器人用户 ID（即 `$actor->id`） |
| `trigger` | 总是 | `cron` / `event` / `manual` |
| `config` | 总是 | 该机器人在 `task_config[task_key]` 的配置数组 |
| `persona` | 总是 | 机器人人格文本（可为 `null`） |
| `run_id` | 占用后 | 运行记录 ID（`lcoy_bot_task_runs.id`） |
| `dedupe_key` | 占用后 | 本次触发的去重键 |
| `occurrence` | cron / manual | 到期时刻：cron 为 `Y-m-d H:i`，手动为 `Y-m-d H:i:s` |
| `event` | 事件 | 事件类名（`Foo\Bar\Baz`） |
| `buildContext()` 返回值 | 事件 | 仅标量与嵌套标量数组 |

**信封字段优先**：平台字段放在 `buildContext()` 返回值之后合并，任务无法覆盖 `task_key` / `bot_user_id` / `config` / `persona` / `trigger` 等身份字段；Drain 重建上下文时也会再覆盖 `task_key` / `bot_user_id` / `run_id` / `dedupe_key`。

cron 去重键格式：`task_key|bot_user_id|occurrence`（同一分钟实例唯一）。
手动触发去重键带时间戳与随机后缀，重复点击会各生成一次运行（便于调试）。
去重键超过 190 字符时平台自动归一为 `sha256:<hex>`（确定性，同一原始键仍等价去重），避免超过 `dedupe_key` 列宽写入失败。

### 2.4 配置 schema（声明即渲染）

`getConfigSchema()` 决定后台配置表单与 `task_config[task_key]` 的字段：

| schema 字段 | 面板控件 |
|---|---|
| `type: 'string'` | 文本框 |
| `type: 'number'` | 数字框（保存为 number/null） |
| `type: 'boolean'` | 复选框（整行可点击的开关行） |
| `type: 'textarea'` | 多行文本 |
| `type: 'string'` + `options: {值: 标签}` | 下拉选择 |
| `type: 'tag'` | 论坛标签选择器（单选）：读取站点标签，点选或拖入，保存标签 ID 字符串 |
| `type: 'tags'` | 论坛标签选择器（多选）：点选/拖入增删、拖动排序，保存英文逗号分隔的标签 ID 列表 |
| `label` | 字段短标题；缺省时回退 `description`（兼容旧 schema） |
| `description` | 字段说明文案，显示在标题下方 |
| `placeholder` | 文本框占位符；缺省回退 `default` |
| `required: true` | 标题后加 `*`（仅提示，不拦截） |
| `default` | 新建任务项时的默认值 |

```php
public function getConfigSchema(): array
{
    return [
        'tone'    => ['type' => 'string', 'options' => ['friendly' => '亲切', 'formal' => '正式'], 'default' => 'friendly', 'label' => '语气', 'description' => '回复使用的口吻'],
        'dry_run' => ['type' => 'boolean', 'default' => true, 'label' => '仅演练', 'description' => '只记录不发送'],
        'tag'     => ['type' => 'tag', 'required' => true, 'default' => '', 'label' => '目标标签', 'description' => '从论坛标签中选择'],
        'tags'    => ['type' => 'tags', 'required' => false, 'default' => '', 'label' => '附加标签', 'description' => '可多选、可排序'],
    ];
}
```

`tag` / `tags` 的选项由面板从论坛标签（`flarum/tags`）读取并随面板片段下发，无需扩展自行请求；没有任务声明这两类字段时不查询标签表。
未声明的字段不会出现；升级 schema 后界面自动跟随，无需迁移。
`taskConfig` 语义是「键存在即启用」：空数组 `{}` 表示启用并使用全部默认值，删除键即禁用。

---

## 3. BotAction 执行 API

类：`Lcoy\BotPlatform\Action\BotAction`
异常：`Lcoy\BotPlatform\Action\BotActionFailed`（`RuntimeException` 子类）

### 3.1 通用约定

- **注入方式**：构造函数注入 `BotAction`（容器自动解析）。
- **身份**：所有方法第一个参数都是 `User $actor`（`execute()` 的机器人账号）；每次内部请求使用 actor 的干净副本，同一 `$actor` 可连续调用多个方法。
- **底层**：经 Flarum 内部 `Api\Client`（`withActor($actor)`）发 JSON:API 请求，校验、事件、通知、限流、格式化全部原生触发，**不绕过任何权限**。
- **返回值**：解码后的 JSON:API 数组（`data` / `included` / `relationships`）。`find*` / `discussionTags` / `discussionRecipients` 返回单个资源或 `null`。
- **错误**：任何失败抛 `BotActionFailed`，消息直接可读（含 `[状态码]`），可直接进入运行记录 `error` 列；**不存在静默失败**。
- **主要支持范围**：内容（发帖/回复/编辑/删除）、可见性、互动点赞、标签、私信与基础查询为主支持 API；对应上游扩展（`flarum/tags`、`flarum/likes`、`flarum/messages`）未启用时，相关方法以 4xx 失败并给出可读原因。
- **可选扩展**：锁（`flarum/lock`）、置顶（`flarum/sticky`）、私密讨论（`fof/byobu`）按站点启用情况可选支持，未启用时对应方法以 4xx 失败。

### 3.2 方法索引（41 个强类型方法）

> 另有 `action()` 用于调用扩展注册的命名动作（§3.10 / §6）。

| 类别 | 方法（签名省略 `User $actor` 首参） | 依赖 |
|---|---|---|
| 内容 | `reply(int $discussionId, string $content)` · `startDiscussion(string $title, string $content, array $attributes = [], array $tagIds = [])` · `editPost(int $postId, string $content)` · `editDiscussionContent(int $discussionId, string $content)` · `deletePost(int $postId)` · `deleteDiscussion(int $discussionId)` | — |
| 可见性 | `hidePost(int $postId, bool $hidden = true)` · `hideDiscussion(int $discussionId, bool $hidden = true)` | — |
| 讨论状态 | `renameDiscussion(int $discussionId, string $title)` · `lockDiscussion(int $discussionId, bool $locked = true)` · `stickDiscussion(int $discussionId, bool $sticky = true)` | lock / sticky |
| 标签 | `tagDiscussion(int $discussionId, array $tagIds)` · `addTags(int $discussionId, array $tagIds)` · `removeTags(int $discussionId, array $tagIds)` · `discussionTags(int $discussionId): ?array` · `listTags(array $queryParams = [])` · `searchTags(string $query, int $limit = 20)` · `findTag(int\|string $tag): ?array` · `discussionsByTag(string $tagSlug, array $queryParams = [])` | tags |
| 私密讨论 | `startPrivateDiscussion(string $title, string $content, array $userIds = [], array $groupIds = [])` · `privateDiscussions(array $queryParams = [])` · `discussionRecipients(int $discussionId): ?array` · `addPrivateRecipients(int $discussionId, array $userIds = [], array $groupIds = [])` · `removePrivateRecipients(int $discussionId, array $userIds = [], array $groupIds = [])` · `makeDiscussionPublic(int $discussionId, array $tagIds = [])` | byobu |
| 互动 | `likePost(int $postId, bool $liked = true)` | likes |
| 私信 | `sendDirectMessage(int $userId, string $content)` · `startDialog(array $userIds, string $content, array $groupIds = [])` · `sendDialogMessage(int $dialogId, string $content)` · `listDialogs(array $queryParams = [])` · `findDialog(int $dialogId, array $include = []): ?array` · `dialogMessages(int $dialogId, array $queryParams = [])` · `markDialogRead(int $dialogId)` | messages |
| 查询 | `get(string $path, array $queryParams = [])` · `findDiscussion(int $discussionId, array $include = []): ?array` · `findPost(int $postId, array $include = []): ?array` · `findUser(int $userId): ?array` · `recentDiscussions(array $queryParams = [])` · `discussionPosts(int $discussionId, array $queryParams = [])` · `searchUsers(string $query, int $limit = 10)` | — |
| 兜底 | `request(string $method, string $path, array $body = [])` | — |

除 `find*` / `discussionTags` / `discussionRecipients` / `findDialog` / `findTag` 返回 `?array` 外，其余均返回 `array`。

### 3.3 内容

#### `reply(User $actor, int $discussionId, string $content): array`

回复讨论，返回新建 post 资源（`data.id`）。走原生发帖流程（校验、`Posted` 事件、通知、限流）。

```php
$post = $this->actions->reply($actor, 42, '感谢反馈，已记录。');
```

#### `startDiscussion(User $actor, string $title, string $content, array $attributes = [], array $tagIds = []): array`

发起新讨论（首帖即 `$content`），返回 discussion 资源。

- **标签**（依赖 tags）：站点常要求「至少一个主标签 + 一个副标签」。用第 5 个参数 `$tagIds` 传标签（ID 或 slug 均可）在创建时带上；否则机器人没有 `bypassTagCounts` 时会被校验拒绝。
- `$attributes` 放其他可写属性（不要把标签塞这里）。

```php
$discussion = $this->actions->startDiscussion($actor, '周报', '本周进展……', [], ['notice']);
```

#### `editPost(User $actor, int $postId, string $content): array`

编辑帖子内容（需 `edit` 权限；触发 `Revised` 事件与编辑记录）。

#### `editDiscussionContent(User $actor, int $discussionId, string $content): array`

修改讨论正文 = 编辑首帖。内部先 `GET /discussions/{id}?include=firstPost` 定位首帖，再对首帖 `editPost`；机器人需同时能「查看该讨论」与「编辑首帖」，缺一即抛 `BotActionFailed`（讨论不存在/不可见/无首帖也抛）。

#### `deletePost(User $actor, int $postId): array` · `deleteDiscussion(User $actor, int $discussionId): array`

删除（需 `delete` 权限）。删讨论连同全部帖子，不可恢复。

### 3.4 可见性与讨论状态

| 方法 | 说明 | 依赖 |
|---|---|---|
| `hidePost(User $actor, int $postId, bool $hidden = true): array` | 隐藏 / 恢复帖子（`false` 恢复），需 `hide` 权限 | — |
| `hideDiscussion(User $actor, int $discussionId, bool $hidden = true): array` | 隐藏 / 恢复讨论 | — |
| `renameDiscussion(User $actor, int $discussionId, string $title): array` | 走原生 `rename()`：生成「改名了」事件帖并派发通知 | — |
| `lockDiscussion(User $actor, int $discussionId, bool $locked = true): array` | 锁定 / 解锁，会生成锁定事件帖 | lock |
| `stickDiscussion(User $actor, int $discussionId, bool $sticky = true): array` | 置顶 / 取消置顶 | sticky |

### 3.5 标签（依赖 `flarum/tags`）

| 方法 | 说明 |
|---|---|
| `tagDiscussion(User $actor, int $discussionId, array $tagIds): array` | **全量替换**该讨论的标签集合。`$tagIds` 可为 ID 或 slug；结果仍须满足站点标签数量限制与权限 |
| `addTags(User $actor, int $discussionId, array $tagIds): array` | 追加标签（保留现有），内部读取当前标签后合并 |
| `removeTags(User $actor, int $discussionId, array $tagIds): array` | 移除指定标签（保留其余）；传入未挂载标签无副作用；不满足最少标签数会被 API 拒绝 |
| `discussionTags(User $actor, int $discussionId): ?array` | 读取标签资源列表；讨论不可见返回 `null`，无标签返回 `[]`；响应缺 tags 关系（tags 未启用）时抛错 |
| `listTags(User $actor, array $queryParams = []): array` | `GET /tags`；支持 `filter[q]`、`page[limit]`（≤50）、`include=parent` 等 |
| `searchTags(User $actor, string $query, int $limit = 20): array` | 按关键词搜标签；`$limit` 收敛到 1–50 |
| `findTag(User $actor, int\|string $tag): ?array` | 按 ID 或 slug 取单个标签；不存在/不可见返回 `null` |
| `discussionsByTag(User $actor, string $tagSlug, array $queryParams = []): array` | 按标签筛选讨论（`filter[tag]`）。多 slug 逗号分隔（OR），前缀 `-` 排除，`untagged` 表示无标签 |

slug 解析失败会抛可读的 `BotActionFailed`；纯数字一律按 ID 传递。

### 3.6 私密讨论（依赖 `fof/byobu`）

Byōbu 的私密讨论是带收件人（`recipientUsers` / `recipientGroups`）的普通讨论：**回复直接用 `reply()`，查询直接用 `findDiscussion()`**。

#### `startPrivateDiscussion(User $actor, string $title, string $content, array $userIds = [], array $groupIds = []): array`

发起只有收件人可见的私密讨论。

- **Byōbu 自动把机器人加入收件人**，故至少还要有一个*其他*收件用户或用户组；只填自己会本地抛 `BotActionFailed`；机器人自己的 ID 会被忽略。
- 不需要传标签（Byōbu 在存在收件人时跳过标签校验）；私密讨论自动跳过审核。
- 权限：收件用户需 `discussion.startPrivateDiscussionWithUsers`；用户组需 `discussion.startPrivateDiscussionWithGroups`；超过 2 个用户收件人需 `discussion.addMoreThanTwoUserRecipients`；收件人屏蔽私密讨论时需 `discussion.startPrivateDiscussionWithBlockers`。

```php
$discussion = $this->actions->startPrivateDiscussion($actor, '值班交接', '今晚的值班信息……', [42, 43]);
$id = (int) ($discussion['data']['id'] ?? 0);
```

#### `privateDiscussions(User $actor, array $queryParams = []): array`

机器人作为收件人的私密讨论列表（使用 Byōbu `filter[private]`，默认按最近回复排序）。支持 `page[limit]`、`sort`、`include=recipientUsers,recipientGroups` 等。

#### `discussionRecipients(User $actor, int $discussionId): ?array`

返回 `['users' => string[], 'groups' => string[]]`。讨论不存在或不可见返回 `null`；Byōbu 未启用（响应缺收件人关系）抛可读 `BotActionFailed`。

#### `addPrivateRecipients(...)` · `removePrivateRecipients(...)`

签名同为 `(User $actor, int $discussionId, array $userIds = [], array $groupIds = [])`。

先读当前收件人，计算目标集合，只提交发生变化的那一侧关系（未提交的一侧 Byōbu 保持原样）。至少传一个有效 ID，否则本地抛错。

- 追加/移除**他人**需要 `discussion.editUserRecipients` / `discussion.editGroupRecipients`；
- 机器人可移除**自己**（Byōbu 允许成员自主退出，无需额外权限）；
- 改动会生成「收件人已修改」系统帖并通知新收件人；移除后若不再有任何收件人，Byōbu 按自身设置隐藏讨论。

#### `makeDiscussionPublic(User $actor, int $discussionId, array $tagIds = []): array`

转为公开讨论并清空收件人。

- 站点需开启设置 `fof-byobu.makePublic`，机器人需 `discussion.makePublic`，否则 4xx；
- 转为公开后按标签对所有人可见：站点若要求标签，请传 `$tagIds`（依赖 `flarum/tags`）；
- 内部约定：必须同时提交（清空的）`recipientUsers`/`recipientGroups` 关系，否则 Byōbu 的收件人监听器直接跳过、不转换——方法已封装好；讨论不可见/不存在时本地抛可读错误。

### 3.7 互动与私信

#### `likePost(User $actor, int $postId, bool $liked = true): array`

点赞 / 取消（依赖 `flarum/likes`；用的是 Post 资源上 write-only 的 `isLiked` 字段）。

#### 私信（依赖 `flarum/messages`）

| 方法 | 说明 |
|---|---|
| `sendDirectMessage(User $actor, int $userId, string $content): array` | 一对一发私信。两人已有会话则**复用**，不会重复开会话；不能发给自己（本地抛错） |
| `startDialog(User $actor, array $userIds, string $content, array $groupIds = []): array` | 发起群聊：**每次调用都新建**（即使成员相同）；机器人自己的 ID 会被忽略；至少一个有效收件人/用户组，否则本地抛错。投递用户组需站点开启用户组投递且机器人有 `dialog.messageGroups` |
| `sendDialogMessage(User $actor, int $dialogId, string $content): array` | 往已有会话发消息；机器人须是成员且有发言权，否则 `[403]` |
| `listDialogs(User $actor, array $queryParams = []): array` | 机器人的会话列表（默认最近消息在前，仅自己参与的会话） |
| `findDialog(User $actor, int $dialogId, array $include = []): ?array` | 单个会话；不存在或非成员返回 `null`。常用字段 `attributes.lastMessageId`、`attributes.unreadCount` |
| `dialogMessages(User $actor, int $dialogId, array $queryParams = []): array` | 会话消息列表（自动补 `filter[dialog]`，默认最新在前）；每条有 `attributes.number`（会话内序号）与 `attributes.contentHtml` |
| `markDialogRead(User $actor, int $dialogId): array` | 标记已读到最新一条；只前移不回退、幂等；会话不可见抛可读错误 |

```php
$msg = $this->actions->sendDirectMessage($actor, 42, '你好，这是今日提醒……');
$msgs = $this->actions->dialogMessages($actor, $dialogId, ['page' => ['limit' => 20]]);
```

**权限**：发消息需分组权限 `dialog.sendMessage`；收件人关闭新会话时 `[422]`（机器人另有 `dialog.messageUsersWithoutPermission` 除外）。

**限流**（`flarum/messages` 默认）：同账号两条消息间隔 ≥ 10 秒；每小时最多新开 10 个会话、触达 20 人。高频机器人请在权限页勾选「免限流发送私信」（`dialog.sendMessageWithoutThrottle`）；否则被限流时以 `[429]` 失败（可重试）。

### 3.8 查询（读）

#### `get(User $actor, string $path, array $queryParams = []): array`

以机器人可见范围读任意 JSON:API 资源；`$queryParams` 原样传入（`filter` / `page` / `include` / `sort`）。错误（含 404）均抛 `BotActionFailed`。

#### `findDiscussion(User $actor, int $discussionId, array $include = []): ?array` · `findPost(User $actor, int $postId, array $include = []): ?array` · `findUser(User $actor, int $userId): ?array`

取单个资源；**不存在或不可见返回 `null`**（仅 404 归一，其余错误照常抛）。`$include` 例如 `['user', 'tags', 'firstPost']`。

```php
$d = $this->actions->findDiscussion($actor, $id, ['user', 'tags', 'firstPost']);
if ($d === null) {
    return; // 目标被删或不可见：静默跳过这一轮
}
```

#### `recentDiscussions(User $actor, array $queryParams = []): array` · `discussionPosts(User $actor, int $discussionId, array $queryParams = []): array`

讨论列表（默认最近回复排序）与某讨论的帖子列表（已填 `filter[discussion]`）。

#### `searchUsers(User $actor, string $query, int $limit = 10): array`

按关键词搜索用户；**需 `searchUsers` 权限**（「查看用户列表」），否则 `[403]`；`$limit` 收敛到 1–50。

### 3.9 兜底：`request`

```php
request(User $actor, string $method, string $path, array $body = []): array
```

以机器人身份调用任意 JSON:API 端点（投票、第三方扩展资源等）。上面没封装的都用它——平台刻意不为每个第三方扩展做封装，避免硬依赖。`$method` 取 `GET` / `POST` / `PATCH` / `DELETE`。

```php
// 通用示例：某扩展注册的 type 为 acme-items 的资源
$this->actions->request($actor, 'POST', '/acme-items', [
    'data' => [
        'type' => 'acme-items',
        'attributes' => ['title' => '示例条目'],
    ],
]);
```

> 私密讨论（byobu）与私信（messages）已封装为专用方法（§3.6 / §3.7），不要自己拼 `/dialogs` 新建载荷——那套载荷并不存在；Byōbu 收件人关系名是 `recipientUsers` / `recipientGroups`；`flarum/messages` 新建会话走 `POST /dialog-messages`（已在 `sendDirectMessage` / `startDialog` 中封装）。

### 3.10 扩展动作：`action`

```php
action(User $actor, string $name, array $input = [], ?ActionContext $context = null): mixed
```

调用任意已注册的扩展动作（平台内置 Provider 或第三方扩展通过 `Extend\BotActions` 注册的 `BotActionHandler`）。输入按动作的 `input` schema 校验并填充默认值，权限与错误归一规则见 §6；内置 tags / likes / messages / byobu 动作清单见 §6.6。

```php
$post = $this->actions->action(
    $actor,
    'blog:post.create',
    ['title' => '周报', 'content' => '本周进展……'],
    ActionContext::fromTaskContext($actor, $context),
);
```

- 任务内推荐传 `ActionContext::fromTaskContext($actor, $context)`，把 `botUserId` / `taskKey` / `runId` / `trigger` 带给动作提供者；
- 手动调用可省略 `$context`，平台自动以 `forActor($actor)` 兜底；
- 未知动作、输入校验失败、执行异常统一抛 `BotActionFailed`（消息含动作名）；缺少动作声明的能力抛 `CapabilityDenied`（终态失败，不重试）。

---

## 4. 授权与能力校验

### 4.1 两层防线

1. **执行前预检**：`CapabilityGuard` 以机器人 actor 对 `getRequiredCapabilities()` 逐项调用
   `$actor->can($ability, $type->capabilityArguments($ability, $context))`；
   任一被拒抛 `CapabilityDenied` → 运行记录直接终态 `failed`（**不会重试**）。
2. **动作时原生校验**：`BotAction` 的每个内部请求仍走 Flarum Policy / Gate，权限不足返回 `[403]`。

因此机器人账号**不要设为管理员**（管理员绕过全部 Policy，预检形同虚设；`BotRegistrar` 会拒绝管理员账号）。

### 4.2 capabilityArguments 用法

当 ability 需要目标模型（如 `discussion.reply` 针对某个讨论）时覆盖：

```php
public function getRequiredCapabilities(): array
{
    return ['discussion.reply'];
}

public function capabilityArguments(string $ability, array $context): mixed
{
    return \Flarum\Discussion\Discussion::find((int) ($context['discussion_id'] ?? 0));
}
```

常见 ability 名（具体以站点「权限」页与所装扩展的 Policy 为准）：

- 内容：`discussion.start`、`discussion.reply`、`discussion.rename`、`discussion.editPosts`、`discussion.hidePosts`、`discussion.delete`
- 状态与标签：`discussion.hide`、`discussion.lock`（lock）、`discussion.stick`（sticky）、`discussion.tag`（tags）
- 私密讨论：`discussion.startPrivateDiscussionWithUsers`、`discussion.startPrivateDiscussionWithGroups`、`discussion.editUserRecipients`、`discussion.editGroupRecipients`、`discussion.makePublic`
- 用户与私信：`searchUsers`、`dialog.sendMessage`、`dialog.messageGroups`

完整能力需求可在 `GET /api/bot-platform/tasks` 的 `requiredCapabilities` 字段查看。

---

## 5. 错误处理、重试与幂等

### 5.1 错误消息

`BotActionFailed` 的消息面向管理员，例如：

```
机器人「摘要助手」执行 POST /posts 被拒绝：[403] 您没有权限执行此操作。
```

两种处理方式：

```php
// A) 让它冒泡（推荐）：运行记录 error 列即异常消息，平台按策略重试（最多 3 次）
$this->actions->reply($actor, $id, $content);

// B) 主动分支：目标已删除就静默结束
try {
    $this->actions->editDiscussionContent($actor, $id, $body);
} catch (\Lcoy\BotPlatform\Action\BotActionFailed $e) {
    if (str_contains($e->getMessage(), '[404]')) {
        return;
    }
    throw $e;
}
```

| 消息片段 | 含义与处理 |
|---|---|
| `[403]` | 机器人无权限 → 检查 `Bots` 分组授权 |
| `[404]` | 目标不存在或不可见（`find*` 方法已归一为 `null`） |
| `[422]` / `validation` | 内容不合规（标题/正文、违禁词、标签数量、收件人不可达等）→ 重试通常无效 |
| `[429]` | 触发限流（如私信发送过快）→ 可重试；见 §3.7 限流说明 |
| `HTTP 5xx（响应不是有效的 JSON:API 错误体）` | 非 JSON:API 的失败响应（HTML 错误页、502 等）也按 `BotActionFailed` 抛出，不会被当成空结果或 404 |

### 5.2 重试语义

| 情形 | 结果 |
|---|---|
| `execute()` 抛出普通异常 | 本次尝试记为失败，运行回到 `pending`（`error` 保留可读原因），下一波 Drain 重试；最多 **3 次**尝试（含首次），用尽后终态 `failed` |
| `CapabilityDenied`（能力预检拒绝） | 直接终态 `failed`，不重试 |
| 任务类型被移除（扩展禁用） | 直接终态 `failed`，错误说明任务未注册 |
| 机器人账号不存在/被禁用 | 终态 `skipped`（环境状态，非执行错误） |
| 运行卡在 `pending`/`running` 超过 `stale.minutes` | tick 清扫为 `failed`（worker 崩溃自愈；即使 `tick.enabled` 关闭也执行清扫） |

### 5.3 幂等

`reply`、`startDiscussion`、`editPost`、`sendDirectMessage` 等写操作**非幂等**：任务重试（最多 3 次）可能重复执行。两种防护任选：

- 覆盖 `dedupeKey()`（如按目标帖子/按天），平台在占用层直接挡住同一实例的重复触发；
- 或先查后写：`findDiscussion()` / `discussionPosts()` / `dialogMessages()` 确认未处理过再执行。

> 注意：`dedupeKey()` 挡住的是**重复触发**；同一次运行内的**重试**仍可能重复执行已成功的动作。需要严格一次时，在 `execute()` 中用「先查后写」并保持查询条件幂等。

---

## 6. 扩展动作接入（Action Provider）

除了使用 `BotAction` 的 41 个强类型方法，任何扩展都可以实现 `BotActionHandler`，把自己的能力注册成机器人可调用的**命名动作**，由平台统一发现、输入校验、能力预检、错误归一与目录展示，无需修改平台核心。

### 6.1 契约

命名空间 `Lcoy\BotPlatform\Contracts`：

```php
interface BotActionHandler
{
    public function name(): string;

    /** @return array<string, mixed> */
    public function describe(): array;

    public function handle(User $actor, array $input, ActionContext $context): mixed;
}
```

- `name()`：全局唯一动作名，1..100 字符，建议 `扩展id:资源.动作`（如 `blog:post.create`）。`core:`、`lcoy:`、`bot-platform:` 为平台保留前缀，仅内置 Provider 可注册。
- `describe()`：返回描述符 `label`（必填展示名）、`description`、`group`、`capabilities`（无参能力名列表）、`input`（输入 schema）。
- `handle()`：必须以传入的 `$actor` 身份执行（推荐注入 `BotAction` 走 JSON:API / 原生 Gate，不要绕过权限直接写库）；返回 JSON 可序列化数据（数组 / 标量 / null）。
- `ActionContext`：只读运行上下文，字段 `botUserId`、`taskKey`、`runId`、`trigger`。任务内用 `ActionContext::fromTaskContext($actor, $context)` 构造；手动调用可省略，由注册表用 `ActionContext::forActor($actor)` 兜底。
- `BotActionProvider`（可选）：多动作提供者契约，只需实现 `handlers(): array` 返回若干 `BotActionHandler`，适合一个扩展或一个领域集中注册多个动作；注册表会展开并逐个校验名称/冲突/优先级。单动作类与多动作 Provider 可混用。

`input` schema 支持的类型与约束与任务配置表单一致：`string` / `text` / `integer` / `number` / `boolean` / `select` / `array`，约束 `required` / `default` / `enum` / `min` / `max`。未知类型平台不拦截，留给扩展自行校验（保证契约向前兼容）。`integer` / `number` 接受整数/数值字符串并转换，`enum` 使用严格比较。

### 6.2 最小示例与注册

```php
namespace Acme\Blog\Actions;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Contracts\ActionContext;
use Lcoy\BotPlatform\Contracts\BotActionHandler;

final class CreatePostAction implements BotActionHandler
{
    public function __construct(private readonly BotAction $actions)
    {
    }

    public function name(): string
    {
        return 'blog:post.create';
    }

    public function describe(): array
    {
        return [
            'label' => '创建博客文章',
            'description' => '以机器人身份在博客扩展中创建文章。',
            'group' => 'blog',
            'capabilities' => ['blog.createPost'],
            'input' => [
                'title' => ['type' => 'string', 'required' => true],
                'content' => ['type' => 'text', 'required' => true],
                'status' => ['type' => 'select', 'enum' => ['draft', 'published'], 'default' => 'draft'],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->request($actor, 'POST', '/blog-posts', [
            'data' => [
                'type' => 'blog-posts',
                'attributes' => [
                    'title' => $input['title'],
                    'content' => $input['content'],
                    'status' => $input['status'],
                ],
            ],
        ]);
    }
}
```

在你的扩展 `extend.php` 注册：

```php
use Flarum\Extend;
use Lcoy\BotPlatform\Extend\BotActions;

return [
    (new BotActions())->add(\Acme\Blog\Actions\CreatePostAction::class),
];
```

- 注册走容器绑定 `lcoy.bot-platform.action-handlers`（`Container::extend()` 追加），与扩展加载顺序无关；
- bot-platform 未启用时该绑定无人读取，不产生任何副作用；
- Provider 实例由容器惰性解析，可正常构造函数注入 `BotAction`、仓储、设置等依赖；
- `BotActions::add($class, int $priority = 100)` 的 `$class` 可以是 `BotActionHandler` 或 `BotActionProvider` 实现类，第二个参数为优先级（默认 100）。

### 6.3 调用与错误语义

任务内可继续用 `BotAction::action()`（§3.10），也可直接注入 `BotActionRegistry` 调用 `call($actor, $name, $input, $context)`：

- **输入校验**：按 `input` schema 校验并填充 `default`，多处错误聚合为一条可读消息；缺失必填、类型不符、`enum` 不匹配、超出 `min`/`max` 都抛 `BotActionFailed`（消息含动作名）。
- **能力预检**：`describe()['capabilities']` 里的无参能力在调用前经 `$actor->can($ability)` 预检，拒绝抛 `CapabilityDenied`（终态失败、不重试，原因写入运行记录）；需要资源参数的权限请在 `handle()` 内用 `$actor->can($ability, $resource)` 走原生 Gate。
- **异常归一**：未知动作抛 `BotActionFailed`；handler 抛出的 `BotActionFailed` / `CapabilityDenied` 原样透传；其他异常包装为 `BotActionFailed`（含动作名与原因，保留 previous）。重试语义与 §5.2 一致（`CapabilityDenied` 终态，其余失败按任务重试）。
- **审计**：调用发生在任务运行内时，错误与结果仍归属该 `task_key` 的运行记录；`ActionContext` 把 `botUserId` / `taskKey` / `runId` / `trigger` 传给 Provider，便于其日志关联。

### 6.4 主动适配（内置 Provider）与第三方适配的协调方案

主动适配与第三方适配不是两套机制：**内置 Provider 与第三方扩展使用同一契约、同一注册表、同一权限与审计链路**，内置没有任何绕过注册表的特权旁路。

| 规则 | 说明 |
|---|---|
| 命名空间归属 | 动作名以能力归属方为前缀：核心 Flarum 原语与平台原语使用保留前缀 `core:` / `lcoy:` / `bot-platform:`（仅内置 Provider 可注册）；针对上游扩展的适配使用上游前缀（如 `tags:`、`likes:`、`messages:`、`byobu:`）；第三方扩展自己的动作使用自身扩展 ID 前缀（如 `blog:`、`acme-shop:`），避免抢占他人前缀 |
| 内置适配定位 | 平台主动适配（tags / likes / messages / byobu，共 22 个动作，见 §6.6）已以 `priority = 0` 的内置 Provider 注册，作为**基线实现**；旧 `BotAction` 强类型方法保留不删且实现不变，任务代码不破 |
| 第三方默认优先级 | `BotActions::add()` 默认 `priority = 100`，高于内置基线：第三方/上游扩展注册同名动作即可**显式覆盖**内置适配（记 warning 日志，动作目录 `provider` 显示实际提供者），无需站长改平台代码 |
| 冲突策略 | 相同优先级重名直接 fail-fast 抛 `RuntimeException`，启动即暴露并列出两个提供者类；不静默覆盖。不同优先级按高者生效并记日志（覆盖内置记 warning，低优先级被忽略记 info） |
| 保留前缀保护 | 非内置 Provider 注册 `core:` / `lcoy:` / `bot-platform:` 前缀动作会被跳过并记 warning，避免第三方意外占用未来核心动作名 |
| 坏 Provider 隔离 | Provider 构造失败、动作名空/超长、非法保留前缀只跳过该 Provider 并记 warning；`describe()` 抛错的动作不进入目录，不影响其他 Provider；未启用扩展的类不会出现在绑定中 |
| 跨扩展互通 | 任何任务或 Provider 都可调用任一已注册动作（`BotAction::action()` 或 `BotActionRegistry::call()`）；内置动作可被第三方任务复用，第三方动作也可被平台任务与面板编排复用 |
| 权限与审计统一 | Provider 必须经 `$actor` 走原生 API / Gate；`capabilities` 仅做无参预检与目录展示；动作调用始终落在平台运行记录与日志内，错误/重试语义与强类型方法一致 |
| 兼容与演进 | `Lcoy\BotPlatform\Contracts` 稳定：接口方法不增不减，描述符字段只增不删；`ActionContext` 只增可选字段；`input` schema 未知类型平台放行、由扩展自校验；目录 API 字段只增不删 |

落地路线：

1. **第一期（已完成）**：契约 + 注册表 + `Extend\BotActions` + `BotAction::action()` + 目录 API；现有强类型方法保持不变，第三方可立即接入；
2. **第二期（已完成）**：tags / likes / messages / byobu 主动适配已迁为 `priority = 0` 的内置 Provider（`BotActionProvider` 多动作注册），旧方法保留兼容；
3. **第三期（待做）**：可选通用动作任务（按动作名 + 参数编排），后台面板直接展示内置与第三方动作目录及来源扩展。

### 6.5 动作目录

管理员可随时查看已加载动作（名称、描述、输入 schema、能力、提供者类、来源扩展），排查冲突或确认扩展接入成功：

```bash
curl -s -H "Authorization: Token <admin token>" \
  "https://your-forum/api/bot-platform/actions" | jq '.rows[] | {name, label, group, provider, source}'
```

字段说明见 §8.3。

### 6.6 内置动作一览（第二期）

以下动作由平台内置 Provider 以 `priority = 0` 自动注册（依赖对应扩展启用；调用仍走原生 API，扩展未启用时以 4xx / `BotActionFailed` 失败）。第三方/上游扩展可注册同名动作并使用更高优先级覆盖。

**tags（依赖 `flarum/tags`，8 个）**

| 动作名 | 参数（`?` 可省略，含默认值） | 对应 BotAction |
|---|---|---|
| `tags:discussion.set` | `discussionId`、`tagIds[]` | `tagDiscussion()` |
| `tags:discussion.add` | `discussionId`、`tagIds[]` | `addTags()` |
| `tags:discussion.remove` | `discussionId`、`tagIds[]` | `removeTags()` |
| `tags:discussion.list` | `discussionId` | `discussionTags()` |
| `tags:list` | `queryParams?[]` | `listTags()` |
| `tags:search` | `query`、`limit?`（默认 20，1–50） | `searchTags()` |
| `tags:find` | `tag`（ID 或 slug） | `findTag()` |
| `tags:discussion.byTag` | `tagSlug`、`queryParams?[]` | `discussionsByTag()` |

**likes（依赖 `flarum/likes`，1 个）**

| 动作名 | 参数 | 对应 BotAction |
|---|---|---|
| `likes:post.like` | `postId`、`liked?`（默认 true） | `likePost()` |

**messages（依赖 `flarum/messages`，7 个）**

| 动作名 | 参数 | 对应 BotAction |
|---|---|---|
| `messages:direct.send` | `userId`、`content` | `sendDirectMessage()` |
| `messages:dialog.start` | `userIds[]`、`content`、`groupIds?[]` | `startDialog()` |
| `messages:dialog.send` | `dialogId`、`content` | `sendDialogMessage()` |
| `messages:dialog.list` | `queryParams?[]` | `listDialogs()` |
| `messages:dialog.find` | `dialogId`、`include?[]` | `findDialog()` |
| `messages:dialog.messages` | `dialogId`、`queryParams?[]` | `dialogMessages()` |
| `messages:dialog.markRead` | `dialogId` | `markDialogRead()` |

**byobu（依赖 `fof/byobu`，6 个）**

| 动作名 | 参数 | 对应 BotAction |
|---|---|---|
| `byobu:discussion.start` | `title`、`content`、`userIds?[]`、`groupIds?[]` | `startPrivateDiscussion()` |
| `byobu:discussion.list` | `queryParams?[]` | `privateDiscussions()` |
| `byobu:discussion.recipients` | `discussionId` | `discussionRecipients()` |
| `byobu:recipients.add` | `discussionId`、`userIds?[]`、`groupIds?[]` | `addPrivateRecipients()` |
| `byobu:recipients.remove` | `discussionId`、`userIds?[]`、`groupIds?[]` | `removePrivateRecipients()` |
| `byobu:discussion.makePublic` | `discussionId`、`tagIds?[]` | `makeDiscussionPublic()` |

---

## 7. 扩展自有事件接入

平台内置监听器只订阅两个核心事件：

- `Flarum\Post\Event\Posted`（新帖发布）
- `Flarum\Discussion\Event\Started`（新讨论创建）

其他扩展的自有事件，在你的 `extend.php` 中监听并调用 `EventPlanner::dispatch()` 即可接入，**无需改平台核心**：

```php
use Flarum\Extend;
use Lcoy\BotPlatform\Event\EventPlanner;

return [
    (new Extend\Event())->listen(
        \Acme\Shop\Event\OrderPlaced::class,
        static function (\Acme\Shop\Event\OrderPlaced $event): void {
            resolve(EventPlanner::class)->dispatch($event);
        }
    ),
];
```

然后在任务类型里订阅同一事件类：

```php
public function getEvents(): array
{
    return [\Acme\Shop\Event\OrderPlaced::class];
}

public function buildContext(object $event): array
{
    // 只做属性读取，禁止查库
    return ['target_id' => (int) $event->order->id, 'user_id' => (int) $event->order->user_id];
}
```

行为保证：

- `EventPlanner::dispatch()` 吞掉一切异常（含日志异常），**绝不会把用户请求打挂**；单个任务 `buildContext()` / `dedupeKey()` 抛错只放弃该条。
- 同一事件唤醒的所有机器人合并排入一个统一 Drain Job。
- 防级联：设置 `lcoy-bot-platform.events.ignore_bot_actors`（默认开）为真时，若事件对象带 `actor` 属性且该 actor 是任一机器人账号，整个事件会被忽略。
- 事件触发去重：默认 `dedupeKey()` 为 `任务key|机器人ID|事件类名|target_id`，即「同一机器人对同一目标只执行一次」；需要更细粒度的任务自行覆盖。

---

## 8. 管理 API

所有端点均要求**管理员**（控制器内 `assertAdmin`）。示例使用管理员 token：

```bash
-H "Authorization: Token <admin token>" -H "Content-Type: application/json"
```

> 后台编排面板的片段与写操作走 `/admin/bot-platform/*`（管理员会话 + CSRF），不属于公共 API；集成请使用下表端点。

### 8.1 机器人账号

| 方法与路径 | 说明 |
|---|---|
| `GET /api/bot-platform/accounts` | 列表。返回 `{rows: [{id, userId, username, isEnabled, priority, persona, taskConfig, createdAt}], total}` |
| `POST /api/bot-platform/accounts` | 注册或更新机器人账号（幂等 upsert） |
| `DELETE /api/bot-platform/accounts/{userId}` | 注销（路径参数是**用户 ID**）。返回 `{deleted: userId}`；不存在 404。只解除平台接管并退出 `Bots` 分组，不删除用户 |

`POST /api/bot-platform/accounts` 请求体：

| 字段 | 类型 | 规则 |
|---|---|---|
| `userId` | int | 必填且为正整数（`"12abc"` 等脏值直接 422）；用户须存在且不是管理员 |
| `isEnabled` | bool | 严格布尔解析（`true/false`、`1/0`、`"true"/"false"`；其他值 422）；新建默认 `true`；更新时省略保持原值 |
| `priority` | int | 严格整数 `1..100`，越大越先执行；新建默认 `50`；更新时省略保持原值 |
| `persona` | string\|null | 人格文本（非字符串/非 null 一律 422，避免静默清空）；更新时省略保持原值 |
| `taskConfig` | object | `{ "<task_key>": { ... } }`，每个值必须是数组；键存在即启用；更新时省略保持原值 |

- 全部校验通过后才注册（避免留下半成品账号）；新账号自动加入 `Bots` 分组。
- 返回：`{id, userId, isEnabled, priority}`（更新时 `id` 为账号记录 ID）。
- 校验失败返回 422 `{error}`（类型不合法不会被 PHP 隐式转换放行）。

```bash
curl -X POST https://your-forum/api/bot-platform/accounts \
  -H "Authorization: Token <admin token>" -H "Content-Type: application/json" \
  -d '{
    "userId": 12,
    "isEnabled": true,
    "priority": 50,
    "persona": "负责每日摘要的机器人，语气简洁。",
    "taskConfig": { "demo-noop": { "message": "每日摘要" } }
  }'
```

### 8.2 任务类型清单

`GET /api/bot-platform/tasks` → `{rows: [...], total}`，每项：

```json
{
  "key": "acme-daily-summary",
  "label": "每日摘要",
  "requiredCapabilities": ["discussion.start"],
  "schedule": "0 9 * * *",
  "events": [],
  "configSchema": { "title": { "type": "string", "default": "今日摘要" } },
  "provider": "Acme\\Greeter\\Task\\DailySummaryTask",
  "source": { "id": "acme-greeter", "title": "Acme Greeter" }
}
```

`source.id` 为 Flarum 扩展 ID（解析失败为 `null`），`source.title` 为扩展标题（解析失败回退短类名）。

### 8.3 动作目录

`GET /api/bot-platform/actions` → `{rows: [...], total}`，每项：

```json
{
  "name": "blog:post.create",
  "label": "创建博客文章",
  "description": "以机器人身份在博客扩展中创建文章。",
  "group": "blog",
  "capabilities": ["blog.createPost"],
  "input": { "title": { "type": "string", "required": true } },
  "provider": "Acme\\Blog\\Actions\\CreatePostAction",
  "source": { "id": "acme-blog", "title": "Acme Blog" }
}
```

- `provider` 为实际生效的提供者类（发生优先级覆盖时为高优先级者）；
- `source.id` 为 Flarum 扩展 ID（解析失败为 `null`），`source.title` 为扩展标题（失败回退短类名）；
- 构造失败、名称非法、占用平台保留前缀的 Provider 不会出现；`describe()` 抛错的动作不进入目录。

### 8.4 运行记录

`GET /api/bot-platform/runs`

| 查询参数 | 说明 |
|---|---|
| `page` | 页码（默认 1，每页 20，越界回落到末页） |
| `task` | 按任务 key 精确筛选 |
| `status` | `pending` / `running` / `success` / `failed` / `skipped`（未知值忽略） |
| `bot` | 按机器人用户 ID 筛选 |

返回：

```json
{
  "rows": [{
    "id": 101,
    "taskKey": "acme-daily-summary",
    "botUserId": 12,
    "status": "failed",
    "dedupeKey": "acme-daily-summary|12|2026-12-24 09:00",
    "attempts": 3,
    "error": "BotActionFailed: ...",
    "payload": { "trigger": "cron", "occurrence": "2026-12-24 09:00" },
    "claimedAt": "2026-12-24 09:00:03",
    "startedAt": "2026-12-24 09:00:04",
    "finishedAt": "2026-12-24 09:00:09"
  }],
  "total": 1,
  "page": 1,
  "pageCount": 1
}
```

### 8.5 统计快照

`GET /api/bot-platform/stats`：

```json
{
  "tasks": 3,
  "bots": { "total": 2, "enabled": 1 },
  "runs": {
    "last24h":  { "total": 20, "pending": 1, "running": 0, "success": 18, "failed": 1, "skipped": 0 },
    "last7d":   { "total": 140, "pending": 1, "running": 0, "success": 130, "failed": 8, "skipped": 1 },
    "retained": { "total": 420, "pending": 1, "running": 0, "success": 400, "failed": 15, "skipped": 4 }
  },
  "successRate7d": 94.2
}
```

`last24h` / `last7d` 按运行记录创建时间滚动窗口；`retained` 为保留期内全量。`successRate7d` 只计 `success + failed`（`skipped` 与进行中不计），无已结束运行时为 `null`。

### 8.6 手动触发

`POST /api/bot-platform/run`，请求体：

| 字段 | 规则 |
|---|---|
| `taskKey` | 必填，必须是已注册的任务 key，否则 422 |
| `userId` | 可选；为正整数时只跑这一个（须启用、用户仍存在且订阅了该任务；`"12abc"` 等非整数 422），省略/`0`/空串时对**全部**启用且订阅该任务的机器人各跑一次 |

与调度触发完全同构（占用 `dedupe_key`、入队、worker 内能力检查与执行）；去重键带时间戳 + 随机后缀，重复点击会各生成一次运行。

返回：

```json
{ "ok": true, "queued": [{ "userId": 12, "runId": 101 }], "skipped": [] }
```

失败场景：未知任务 / 脏 `userId` / 无目标机器人 / 全部目标被校验或去重拒绝 422 `{ok:false, error}`（全拒时额外带 `queued: []` 与 `skipped`，便于面板直接显示原因）；入队异常 500。`skipped` 项形如 `{userId, reason}`（如去重冲突或 `validateContext` 拒绝原因）。

### 8.7 平台设置

`POST /api/bot-platform/settings` —— 只接受白名单键（其余忽略），返回全部平台设置当前值 `{settings: {...}}`；校验失败 422 `{error, keys}`。所有数值/布尔键严格校验（`"3abc"`、`"3.5"`、`"maybe"` 之类直接 422，不会被 `(int)`/`(bool)` 静默转换）。

| 键 | 取值 | 说明 |
|---|---|---|
| `lcoy-bot-platform.tick.enabled` | bool（默认 true） | 调度心跳开关：关闭后只保留卡死记录自愈清扫，不规划、不占用、不入队（事件/手动触发仍会执行） |
| `lcoy-bot-platform.tick.frequency` | `minute` / `5min` / `10min` / `15min` / `30min` / `hour` | 心跳频率 |
| `lcoy-bot-platform.runs.retention_days` | int ≥ 1（默认 30） | 终态运行记录保留天数（每日 03:30 修剪） |
| `lcoy-bot-platform.stale.minutes` | int ≥ 1（默认 120） | `pending`/`running` 超过该分钟数由 tick 清扫为 `failed` |
| `lcoy-bot-platform.events.ignore_bot_actors` | bool（默认 true） | 忽略机器人自己触发的事件（防级联） |
| `lcoy-bot-platform.dispatch.concurrency` | `1..16`（默认 4） | 共享子进程池并发数；每波领取量自动取 `4 × 并发数` |

```bash
curl -X POST https://your-forum/api/bot-platform/settings \
  -H "Authorization: Token <admin token>" -H "Content-Type: application/json" \
  -d '{"lcoy-bot-platform.dispatch.concurrency": 8}'
```

---

## 9. 调试与验证

- **面板**：后台 → 机器人 → Bot Platform 设置页 →「机器人编排」标签，机器人卡片对应任务的「运行」按钮可手动触发；
- **命令行（论坛根目录）**：

```bash
php flarum bot-platform:tick --dry-run   # 打印本分钟到期计划，不占用、不入队
php flarum bot-platform:tick             # 真实触发一次心跳
php flarum list | grep bot-platform      # 查看可用命令
```

- **运行记录**：`GET /api/bot-platform/runs?task=<key>&status=failed` 看 `error` 列；常见错误即 `BotActionFailed` 的可读消息；
- **扩展加载确认**：`GET /api/bot-platform/tasks` 里检查 `source` 与 `key`；面板任务池顶部显示「已加载 N 个任务 · 来自 M 个扩展」；
- **查看队列**：`php flarum queue:work` 处理统一 Drain Job；更新代码或启用扩展后执行 `php flarum queue:restart`。

所有方法签名以 [src/Action/BotAction.php](src/Action/BotAction.php)、任务契约以 [src/Task/BotTaskType.php](src/Task/BotTaskType.php) 为准。
