# Bot Platform

Flarum 2.x 通用机器人自动化框架。平台提供**运行基础设施**（账号、触发、队列、授权、幂等、运行记录）与一组核心 `BotAction` API（发帖、回复、互动点赞、标签、私信等），不内置业务任务；具体任务由其他扩展通过 `BotTaskTypes` 扩展点注册。

- 包名：`lcoy/bot-platform`　命名空间：`Lcoy\BotPlatform`
- 依赖：Flarum `^2.0`（在 2.1.0 上验证）、PHP `^8.3`
- 扩展开发者请直接看 **[API.md](API.md)**：`BotAction` 全部方法的签名、权限、错误处理。

---

## 1. 架构与执行链路

四层职责分离：

| 层 | 职责 | 关键类 |
|---|---|---|
| 机器人账号层 | 谁是机器人、启停、权重、人格、启用了哪些任务 | `Bot\BotAccount`、`Bot\BotAccountService`、`Bot\BotRegistrar` |
| 触发层 | 判断「该不该跑」，只入队不执行 | `Schedule\SchedulePlanner`、`Console\TickCommand`、`Event\EventPlanner` |
| 任务扩展点 | 任务契约与注册表，核心不依赖具体任务 | `Task\BotTaskType`、`Task\TaskTypeRegistry`、`Extend\BotTaskTypes` |
| 执行与隔离层 | 统一 Drain 队列、并发池、能力校验、幂等占用、运行记录 | `Job\BotDrainJob`、`Run\TaskPoolRunner`、`Run\TaskExecutor`、`Capability\CapabilityGuard`、`Run\RunManager` |

一次执行的生命周期：

```
触发(cron/事件/手动)
  → validateContext() 校验
  → RunManager::claim() 单条 INSERT 占用 dedupe_key（唯一索引兜底幂等）
  → 完整上下文（仅标量）写入运行记录 context，排入一个统一 BotDrainJob
  → worker 取出 Drain：从库里按权重领取可执行运行（每波最多 4 × 并发数 条）
  → 单条内联 TaskExecutor；多条交 TaskPoolRunner 共享子进程池（concurrency 上限）
  → CapabilityGuard 以机器人 actor 逐项 User::can()
  → BotTaskType::execute($context, $actor)（内部走 BotAction → 原生 JSON:API）
  → 运行记录终态：success / failed / skipped
```

---

## 2. 安装与启用

### 2.1 安装

论坛根目录 `composer.json` 加入路径仓库并 require：

```json
{
    "repositories": [
        { "name": "lcoy-bot-platform", "type": "path", "url": "vendor/lcoy/bot-platform", "options": { "symlink": true } }
    ],
    "require": { "lcoy/bot-platform": "@dev" }
}
```

```bash
composer update lcoy/bot-platform --no-scripts
php flarum extension:enable lcoy-bot-platform
php flarum migrate
```

`migrate` 会创建（表名自动带站点前缀）：

- `lcoy_bot_accounts`：机器人账号（静态配置）
- `lcoy_bot_task_runs`：运行记录（动态状态，`dedupe_key` 唯一索引）
- 名为 `Bots` 的隐藏分组（ID 写入设置 `lcoy-bot-platform.group_id`），不授予任何权限
- 各项查询索引（`(status, created_at)` 覆盖统计窗口、`(task_key, status, id)` 覆盖筛选+分页排序、机器人与去重索引）

### 2.2 运行前置（必须）

```cron
# 系统 crontab：驱动 tick 与每日修剪
* * * * * cd /path/to/forum && php flarum schedule:run >> /dev/null 2>&1
```

```bash
# 原生队列 worker 常驻（单 worker 即可并发，见 §6.2）
php flarum queue:work
```

验证：

```bash
php flarum list | grep bot-platform          # 应看到 tick / prune
php flarum schedule:list | grep bot-platform # tick（按频率）+ prune（每日 03:30）
```

> **更新代码或启用扩展后**执行 `php flarum queue:restart`：worker 是长驻进程，旧进程会报 `Job is incomplete class: ...`。

---

## 3. 快速开始

1. **准备机器人用户**：按普通方式创建 Flarum 用户。管理员账号会被拒绝（管理员绕过全部策略，会让授权检查形同虚设）。
2. **注册机器人并启用任务**：

```bash
curl -X POST https://your-forum/api/bot-platform/accounts \
  -H "Authorization: Token <管理员 token>" -H "Content-Type: application/json" \
  -d '{
    "userId": 12,
    "isEnabled": true,
    "priority": 50,
    "persona": "负责每日摘要的机器人，语气简洁。",
    "taskConfig": { "demo-noop": { "message": "每日摘要" } }
  }'
```

- 注册即自动加入 `Bots` 分组；注销即退组。
- 若站点启用 `fof/terms` 强制条款：机器人无法在前台点击同意，平台会自动代为接受现行全部强制条款（忽略可选条款）——注册时写入、首次启动补偿存量机器人（之后启动零查询快速跳过）、条款新增/更新后全量刷新并更新同步标记、每次执行任务前轻量自愈。无需手工操作；未启用 `fof/terms` 时安全空转。
- `taskConfig`：**键存在即启用**该任务，值为配置数组（`{}` 表示用默认配置）；删除键即禁用。
- `priority`：调度权重 `1..100`（默认 50），越大越先启动；省略时新建用默认、更新保持原值。

3. **授权**：查看任务所需能力，然后在 **后台 → 权限** 只勾选 `Bots` 需要的项。

```bash
curl -s -H "Authorization: Token <管理员 token>" https://your-forum/api/bot-platform/tasks | jq
```

4. **后台操作**：导航「机器人」分组 → Bot Platform 设置页（`/admin#/extension/lcoy-bot-platform`）。
   - 「通用」标签：分区化设置（§8.1）；
   - 「机器人编排」标签（`?tab=panel`）：拖拽分配任务、调权重、编辑人格、立即运行、查看运行记录。

内置 `demo-noop` 只写一行日志（默认未启用），用于跑通链路。

---

## 4. 数据模型与状态机

### 4.1 `lcoy_bot_accounts`

| 列 | 说明 |
|---|---|
| `user_id` | 被接管的用户 ID，唯一 |
| `is_enabled` | 是否启用；停用后任务以 `skipped` 结束并记录原因 |
| `priority` | 调度权重 `1..100`，默认 `50`（旧三档数据已由迁移映射为 1/50/100） |
| `persona` | 人格/备注文本，任务可自由读取 |
| `task_config` | JSON：`{ "<task_key>": { ... } }`，键存在即启用 |

### 4.2 `lcoy_bot_task_runs`

| 列 | 说明 |
|---|---|
| `task_key` / `bot_user_id` | 任务类型 key 与执行身份 |
| `status` | `pending` / `running` / `success` / `failed` / `skipped` |
| `dedupe_key` | **唯一索引**，幂等基石 |
| `claimed_at` / `started_at` / `finished_at` | 占用、首次开跑（重试不覆盖）、终态时间 |
| `attempts` | 任务级尝试次数（Drain 派发前 +1，达到 3 次落终态） |
| `error` | 面向管理员的可读原因（失败/跳过原因） |
| `payload` | 触发上下文摘要（标量 JSON），仅诊断 |
| `context` | 完整执行上下文（标量/嵌套标量数组），统一 Drain 据此重建任务上下文 |

### 4.3 状态流转

```
pending ──beginAttempt──▶ running ──markSuccess──▶ success
                            │
                            ├──markAttemptFailed──▶ pending（记录 error，attempts 保留，等待下一波重试）
                            ├──CapabilityDenied───▶ failed（终态：重试无意义）
                            ├──attempts 用尽（Drain）▶ failed
                            ├──markSkipped────────▶ skipped（终态：账号禁用/不存在）
                            └──sweepStale─────────▶ failed（pending/running 超过 stale.minutes）
```

- **可重试**仅指普通异常：回到 `pending` 并写入 `error`，下一波 Drain 自动重试；达到 `MAX_ATTEMPTS = 3` 次落终态 `failed`。重试时平台跳过已终态的运行。
- 领取用条件 UPDATE 原子抢占（`pending` → `running` 且 `attempts+1`），多个 `queue:work` 并发时同一条运行也只会被一个 worker 执行。
- **权限拒绝是终态**：`CapabilityDenied` 直接 `failed`，不会重试。
- **调度策略跳过**：定时触发错过窗口或上一轮尚未结束时，直接以 `skipped` 终态落库并在 `error` 写明原因，不占用 `pending`、不入队。
- **卡死清扫**：每次 tick 把 `pending`/`running` 超过 `stale.minutes`（默认 120）的记录批量标记 `failed`（worker 崩溃自愈）。
- **修剪**：每日 03:30 删除终态且超过 `runs.retention_days`（默认 30 天）的记录。

静态配置与动态状态分表，清运行记录不会伤到机器人配置。扩展若要建自己的业务表（摘要记录、流水等），遵循 [§10 扩展生态规范](#10-扩展生态规范)。

---

## 5. 编写新的任务类型

实现 `BotTaskType`（推荐继承 `AbstractBotTaskType`），用 `BotTaskTypes` 注册，**无需改核心**。

### 5.1 契约（关键方法）

| 方法 | 调用时机 | 说明 |
|---|---|---|
| `getKey(): string` | 全局 | 唯一 key（字母数字与连字符），进入 dedupe、运行记录与面板；启用后不要改。重复 key 启动期直接抛错 |
| `getLabel(): string` | 面板/API | 显示名 |
| `getRequiredCapabilities(): array` | 每次执行前 | 能力名（如 `discussion.start`、`reply`）；`CapabilityGuard` 以机器人 actor 逐项 `User::can()`，任一拒绝即 `failed` |
| `getSchedule(): ?string` | tick | cron 表达式；纯事件任务返回 `null`。粒度不得粗于 tick 频率 |
| `getEvents(): array` | 事件 | 订阅的事件类名列表；见 §6.3 |
| `getConfigSchema(): array` | 面板/API | 每机器人配置的字段描述，直接驱动后台表单（§5.4） |
| `validateContext(array $context): ?string` | 占用前 | 返回 `null` 通过；返回可读字符串则不入队、不占用 |
| `buildContext(object $event): array` | 事件触发（HTTP 进程） | 从事件提取**标量**上下文；禁止重量级查询 |
| `dedupeKey(array $context): string` | 占用前 | 事件任务的去重语义；cron 由平台按 occurrence 生成（§7） |
| `capabilityArguments(string $ability, array $context): mixed` | 能力校验 | 传给 `User::can()` 的第二参数（如目标 Discussion 模型）；默认 `null` |
| `createJob(array $context): BotTaskJob` | 历史兼容 | 触发链路已改用统一 Drain（按运行记录重建上下文），保留旧实现兼容，一般无需覆盖 |
| `execute(array $context, User $actor): void` | worker | 实际动作；抛异常即可重试，正常返回即成功 |

`$context` 的信封字段（平台注入，任务可直接读）：

| 字段 | 何时有 | 说明 |
|---|---|---|
| `task_key` / `bot_user_id` / `run_id` / `dedupe_key` | 总是 | 平台注入（`run_id`/`dedupe_key` 在占用后补上） |
| `trigger` | 总是 | `cron` / `event` / `manual` |
| `config` | 总是 | 该机器人在 `task_config[task_key]` 的配置数组 |
| `persona` | 总是 | 机器人账号的人格文本（可为 null） |
| `occurrence` | cron / 手动 | 到期时刻：cron 为 `Y-m-d H:i`，手动触发为 `Y-m-d H:i:s` |
| `event` | 事件 | 事件类名（`Foo\Bar\Baz`） |
| 以及 `buildContext()` 的返回值 | 事件 | 仅标量与嵌套标量数组 |

### 5.2 最小实现与注册

```php
// src/Task/DailyGreetingTask.php
namespace Acme\Greeter\Task;

use Flarum\User\User;
use Lcoy\BotPlatform\Task\AbstractBotTaskType;

final class DailyGreetingTask extends AbstractBotTaskType
{
    public function getKey(): string { return 'acme-daily-greeting'; }
    public function getLabel(): string { return '每日问候'; }
    public function getRequiredCapabilities(): array { return ['discussion.start']; }
    public function getSchedule(): ?string { return '0 9 * * *'; }

    public function execute(array $context, User $actor): void
    {
        // 真实动作通过 BotAction（见 API.md）；$actor 即机器人账号
    }
}
```

```php
// extend.php
return [
    (new \Lcoy\BotPlatform\Extend\BotTaskTypes())
        ->add(\Acme\Greeter\Task\DailyGreetingTask::class),
];
```

注册基于容器绑定 `lcoy.bot-platform.task-classes`，**与加载顺序无关**；bot-platform 未启用时也不会出错。类由容器解析，支持构造函数注入。

### 5.3 在 `execute()` 里做真实动作

Flarum 2.x 已移除 1.x 的 `PostReply` / `StartDiscussion` 命令类，发帖入口在 JSON:API 资源层。**不要**照抄旧写法，直接用 `BotAction`：

```php
use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;

public function __construct(private readonly BotAction $actions) {}

public function execute(array $context, User $actor): void
{
    $config = $context['config'] ?? [];

    $this->actions->reply($actor, (int) ($context['discussion_id'] ?? 0), (string) ($config['content'] ?? ''));
}
```

`BotAction` 通过 Flarum 内部 `Api\Client`（`withActor($actor)`）发起 JSON:API 请求：授权、校验、事件、通知、限流、格式化全部原生触发，无需 access token。**不要绕过 Gate 直接写库**；确实需要进程内写入时必须自行保留 `assertCan` 与 `Saving` 等事件派发。

- 任何失败抛 `BotActionFailed`，消息可直接进 `error` 列，带 `[403]` / `[404]` / `[422]` 等状态码；
- 写操作非幂等（`reply`、`startDiscussion` 等）：重试可能重复执行，需用 `dedupeKey()` 或「先查后写」防护（API.md §5.3）；
- 全部方法、参数、权限与示例见 [API.md](API.md)（41 个方法：内容 / 可见性 / 标签 / 私密讨论 / 互动 / 私信 / 查询 / 兜底）。

### 5.4 配置表单：声明即渲染

`getConfigSchema()` 直接驱动后台面板的表单（保存到 `task_config[task_key]`）：

| schema 字段 | 面板控件 |
|---|---|
| `type: 'string'` | 文本框 |
| `type: 'number'` | 数字框（保存为 number/null） |
| `type: 'boolean'` | 复选框（整行可点击的开关行） |
| `type: 'textarea'` | 多行文本 |
| `type: 'string'` + `options: {值: 标签}` | 下拉选择 |
| `type: 'tag'` | 论坛标签选择器（单选）：读取论坛标签，点选或拖入，保存标签 ID |
| `type: 'tags'` | 论坛标签选择器（多选）：点选/拖入增删、拖动排序，保存逗号分隔的标签 ID |
| `label` | 字段短标题；缺省时回退 `description`（兼容旧 schema） |
| `description` | 字段说明文案，显示在标题下方 |
| `placeholder` | 文本框占位符；缺省回退 `default` |
| `required: true` | 标签后加 `*`（仅提示，不拦截） |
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

`tag` / `tags` 的候选项由面板从论坛标签读取并随片段下发（没有任务声明这两类字段时不查询标签表）；表单以卡片式布局展示标题、说明与控件。
未声明的字段不会出现；扩展升级 schema 后界面自动跟随，无需迁移。

### 5.5 确认扩展加载成功

1. **面板**：任务池顶部显示「已加载 N 个任务 · 来自 M 个扩展」，卡片标注「来自 <扩展名>」；
2. **API**：`GET /api/bot-platform/tasks` 每项带 `source: {id, title}`；
3. **运行记录**：执行后 `task_key` 即你的 key。

| 现象 | 原因 |
|---|---|
| 面板没有你的任务 | `BotTaskTypes` 未写进 extend.php / 扩展未启用 / `getKey()` 抛错 |
| 卡片显示「未注册」 | 扩展被禁用/移除，但机器人 `task_config` 仍留着该 key |
| `source.title` 是类名而非扩展名 | 类文件不在 `vendor/<vendor>/<package>/` 下，不影响运行 |

### 5.6 把扩展能力暴露为机器人动作

任务描述「什么时候做什么」，动作（Action Provider）描述「一个可复用的论坛能力」。任何扩展都可以实现 `Lcoy\BotPlatform\Contracts\BotActionHandler`，再用 `(new \Lcoy\BotPlatform\Extend\BotActions())->add(YourAction::class)` 注册；之后任务或其他扩展都能通过 `BotAction::action($actor, 'your-ext:resource.verb', $input, $context)` 调用，无需平台逐个适配：

```php
final class CreatePostAction implements \Lcoy\BotPlatform\Contracts\BotActionHandler
{
    public function __construct(private readonly \Lcoy\BotPlatform\Action\BotAction $actions) {}

    public function name(): string { return 'blog:post.create'; }

    public function describe(): array
    {
        return [
            'label' => '创建文章',
            'group' => 'blog',
            'capabilities' => ['blog.createPost'],
            'input' => ['title' => ['type' => 'string', 'required' => true]],
        ];
    }

    public function handle(\Flarum\User\User $actor, array $input, \Lcoy\BotPlatform\Contracts\ActionContext $context): mixed
    {
        return $this->actions->request($actor, 'POST', '/blog-posts', [/* JSON:API 载荷 */]);
    }
}
```

一个扩展有多个动作时，可实现 `Lcoy\BotPlatform\Contracts\BotActionProvider`，在 `handlers()` 里一次返回多个 `BotActionHandler`（内置 tags/likes/messages/byobu 即如此），注册方式相同。契约字段、`describe()`/`input` schema、错误语义、内置动作清单与命名/覆盖规则见 [API.md §6](API.md#6-扩展动作接入action-provider)。

---

## 6. 触发机制

### 6.1 cron 触发（tick）

`TickCommand` 由 `schedule:run` 按 `tick.frequency` 触发，是刻意轻薄的心跳：

1. 清扫卡死记录（`stale.minutes`，`--dry-run` 除外）——即使 `tick.enabled` 关闭也会执行，保证事件/手动触发的卡死运行能自愈；
2. `tick.enabled` 关闭时在此退出（不规划、不占用、不入队、不推进 last-tick）；
3. `SchedulePlanner` 对每个 cron 任务 × 已启用的订阅机器人，找出 `(lastTick, now]` 窗口内**最后一次**到期实例（`getPreviousRunDate`，O(1)）；若距离到期已超过一个 tick 周期，则标记为错过窗口；
4. 逐条处理：错过窗口的直接记为 `skipped`（写入可读原因）；其余 `validateContext` 后合并为一个批次交给 `TriggerDispatcher`（检查重叠 → 占用 → 排入一个统一 Drain Job）。

坏 cron 表达式（`CronExpression` 解析失败）、构造失败的任务类型、或 `getSchedule()/getEvents()` 抛错都只跳过/记日志该任务自身，不会拖垮整个 tick。

**默认跳过策略**：定时触发错过窗口（延迟超过一个 tick 周期）或同一机器人同一任务上一轮尚未结束时，都跳过并写入一条 `skipped` 运行记录说明原因，不补跑、不排队，等待下一次正常到期；窗口中更早的实例直接忽略，**不倾倒积压**。事件与管理员手动触发不受重叠策略约束。tick 完成时间写入缓存 `lcoy-bot-platform:last-tick`；缓存丢失时保守假设上一分钟刚 tick 过。

```bash
php flarum bot-platform:tick --dry-run   # 只打印计划，不占用、不入队、不推进 last-tick
php flarum bot-platform:tick             # 手动执行一次
```

### 6.2 并发与队列（统一 Drain）

- **单 worker 即可并发**：所有触发只负责 claim 运行记录（完整上下文存入 `context` 列）并排入一个 `BotDrainJob`；Drain 从数据库领取 `pending`（含等待重试）运行，按机器人权重降序，每波最多 `4 × dispatch.concurrency` 条（默认 4 → 16 条，倍率用于保证单波耗时不超出时间预算）。无论任务来自 cron / 事件 / 手动，单 `php flarum queue:work` 都能并行处理。
- **原子领取**：Drain 用条件 UPDATE（`pending` → `running`、`attempts+1`）抢占每条运行；多个 `queue:work` 并发时同一条运行也只会被一个 worker 执行（`running` 行不会被别的 Drain 抢走）。
- **波内并发**：单条任务在当前进程内联执行，省去子进程开销；多条任务交共享子进程池 `Run\TaskPoolRunner`，以最多 `dispatch.concurrency`（默认 4，1..16）个独立 PHP 子进程执行（`php flarum bot-platform:run-task`，隐藏命令）；单任务子进程超时 300 秒。
- **持续清空**：Drain 处理完一波继续取下一波，直到库里没有可执行运行。单次 Drain 时间预算 25 分钟（1500 秒，小于 Job 30 分钟超时）；用尽且仍有积压时会再排一个 Drain 接续。
- **权重排序**：`priority` `1..100` 越大越先占并发槽位；同权重按运行记录 ID 保持触发顺序。
- **幂等空转**：每次触发都排 Drain 是安全的；多余的 Drain 发现没有可执行记录会立即退出。
- 入队失败时本批已占用的记录全部释放（下一窗口可补跑）。
- 起多个 `queue:work` 也能横向扩展（原子领取保证不重复）；但单 worker 已能吃满并发。

| 场景 | 建议 |
|---|---|
| 任务适中 | 默认 4 并发，1 个 `queue:work` |
| 任务成百上千 | 保持 1 个 `queue:work`，按需调大 `concurrency`；也可多开 worker 横向扩展 |
| 单任务分钟级 | 调大 `concurrency`（≤ CPU 核数）；单任务超时 300 秒 |
| 高配机器 | 调大 `concurrency`（≤ CPU 核数），注意 PHP 内存 |

Drain 若被 worker 超时杀掉，残留的 `running` 记录由 tick 的卡死清扫回收为 `failed`。

### 6.3 事件触发

平台内置只监听核心事件（Flarum 2.x 类名）：

| 事件 | 说明 |
|---|---|
| `Flarum\Post\Event\Posted` | 新帖发布（1.x 为 `PostWasPosted`） |
| `Flarum\Discussion\Event\Started` | 新讨论开启（1.x 为 `DiscussionWasStarted`） |

接入其他扩展的事件：自己监听后交给 `EventPlanner::dispatch()`，任务类型在 `getEvents()` 声明事件类名并实现 `buildContext()`。

```php
// 你的 Listener
if (! class_exists(\Lcoy\BotPlatform\Event\EventPlanner::class)) {
    return; // bot-platform 可能未启用，避免硬依赖
}
resolve(\Lcoy\BotPlatform\Event\EventPlanner::class)->dispatch($event);
```

```php
public function getEvents(): array { return [\Acme\Shop\Event\OrderPaid::class]; }

public function buildContext(object $event): array
{
    if ($event instanceof \Acme\Shop\Event\OrderPaid) {
        return ['target_id' => (int) $event->order->id, 'amount' => (int) $event->order->amount_cents];
    }
    return [];
}
```

监听器运行在 HTTP 请求进程里：只做寄存器查询、纯属性读取、占用与入队；任何异常被吞掉并记日志，绝不影响用户请求。`buildContext()` 禁止重量级查询——把 ID 传下去，在 `execute()` 里重新解析。

**防级联**：`events.ignore_bot_actors`（默认 `true`）忽略由机器人账号触发的事件（事件对象 `actor` 属性是已注册机器人用户时跳过），避免 A→B→A 风暴。

### 6.4 手动触发

面板「运行」按钮或 `POST /api/bot-platform/run`（`{taskKey, userId?}`）。去重键带时间戳与随机后缀，不与 cron/事件实例互相吞掉。

---

## 7. 幂等、去重与重试

幂等**不依赖缓存锁**，依赖 `dedupe_key` 唯一索引：触发时单条 INSERT 占用；撞唯一键说明已占用/已执行，直接跳过；入队失败则删除占用。

| 来源 | dedupe_key 格式 |
|---|---|
| cron | `<task_key>|<bot_user_id>|<Y-m-d H:i 到期时刻>` |
| 事件（默认） | `<task_key>|<bot_user_id>|<event>|<target_id>`（同机器人同目标只一次；按天等需求请覆盖 `dedupeKey()`） |
| 手动 | `<task_key>|<bot_user_id>|manual|<Y-m-d H:i:s>|<8 位随机 hex>` |

任务级重试由 Drain 按运行记录 `attempts` 计数（`MAX_ATTEMPTS = 3`，含首次）：可重试失败回到 `pending` 并保留 `error`，下一波 Drain 自动重试；达到上限落终态 `failed` 并保留最近一次可读错误。子进程以退出码 `75` 表示可重试（`RunTaskCommand::EXIT_RETRYABLE`），非 0/75 退出码与 300 秒超时记为本次尝试失败。权限拒绝、未知任务类型直接终态 `failed`；账号禁用/不存在 `skipped`。`BotDrainJob` 自身的 `$tries = 3` 只是队列层兜底。

事件触发时平台信封字段（`task_key`/`bot_user_id`/`trigger`/`config`/`persona`/`run_id`/`dedupe_key`）优先于 `buildContext()` 返回的同名键；上下文只接受标量/嵌套标量数组，含对象会被拒绝且不占用。

---

## 8. 后台界面与管理 API

### 8.1 扩展设置页（分区化）

入口：后台「机器人」分组 → Bot Platform，或 `/admin#/extension/lcoy-bot-platform`。标签：**通用**（设置）+ **机器人编排**（`?tab=panel`）。

原生 `SettingsSection` 分区顺序：

| 分区 | 内容 |
|---|---|
| 编排面板 | 「打开机器人编排面板」按钮 + 说明 |
| 调度心跳 | 启用 tick；心跳频率（每分钟…每小时） |
| 并发与吞吐 | 共享子进程池并发数（1..16，默认 4） |
| 运行记录与自愈 | 保留天数；卡死清扫阈值（分钟） |
| 事件触发 | 忽略机器人自触发（防级联） |

平台不注册自有权限（能力全走 Flarum 原生分组权限），因此没有「权限」标签；所有管理端点要求管理员会话。

### 8.2 机器人编排面板

内嵌在设置页标签 `?tab=panel`，由自定义 `ExtensionPage`（`js/dist/admin.js`）承载，经 `GET /admin/bot-platform/fragment` 拉取服务端渲染片段（`PanelController` + [views/admin/panel.blade.php](views/admin/panel.blade.php)）。交互为原生 HTML5 Drag & Drop，兼容「+ 点击添加」：

- 任务池 → 拖到机器人卡片启用；卡片内拖动排序（行首序号显示当前顺序）；拖回任务池或点 × 禁用；跨卡片拖拽即切换；
- 每张机器人卡片：头像与启停状态标签、权重（1-100 数字框）、启停、移除、人格 / 备注、已启用任务列表；任务行提供「运行」（立即入队）、「配置」（打开右侧配置抽屉，按 schema 生成配置表单，含标题/说明/控件；标签类字段为读取论坛标签的选择器，支持搜索、点选、拖入与拖动排序）；
- 任务配置按「机器人 × 任务」独立保存：任务行显示「默认 / 已配置」状态标记，机器人标题下汇总已配置数量；不同机器人可为同一任务设置不同参数，配置抽屉关闭时自动落库并刷新标记；
- 顶部概览：调度心跳、并发执行、近 24h 运行、7 天成功率四张指标卡，下方元信息条显示 Bot 分组、记录保留、卡死清扫阈值、是否忽略机器人自触发；
- 「运行记录」区按任务 / 状态 / 机器人筛选分页（走 `/api/bot-platform/runs`），表格支持横向滚动，状态以中文徽标显示。

旧地址 `GET /admin/bot-platform` 302 重定向到面板标签页。

### 8.3 管理 API（全部仅管理员）

| 方法与路径 | 说明 |
|---|---|
| `GET /api/bot-platform/accounts` | 列表（`id,userId,username,isEnabled,priority,persona,taskConfig,createdAt`，按权重降序） |
| `POST /api/bot-platform/accounts` | 注册/更新：`userId`、`isEnabled`（默认 true）、`priority`（1..100，省略时新建默认 50/更新保持）、`persona`、`taskConfig`（键⇒配置数组）。新注册拒绝管理员、自动入组 |
| `DELETE /api/bot-platform/accounts/{userId}` | 注销（按用户 ID）：删接管声明、退 Bot 分组，不动用户 |
| `GET /api/bot-platform/tasks` | 已注册任务：`key,label,requiredCapabilities,schedule,events,configSchema,provider,source{id,title}` |
| `GET /api/bot-platform/actions` | 已注册动作目录：`name,label,description,group,capabilities,input,provider,source{id,title}` |
| `GET /api/bot-platform/runs?page=&task=&status=&bot=` | 运行记录分页（每页 20；行含 `error`、`payload` 与各时间戳） |
| `GET /api/bot-platform/stats` | 快照：`tasks`、`bots{total,enabled}`、`runs{last24h,last7d,retained}`（各状态计数 + `total`）、`successRate7d` |
| `POST /api/bot-platform/run` | 立即触发：`{taskKey, userId?}` → `{ok, queued:[{userId,runId}], skipped:[{userId,reason}]}` |
| `POST /api/bot-platform/settings` | 修改设置（白名单键见 §9，区间校验）；返回全部当前值 |

面板 admin 路由（非 JSON:API）：`GET /admin/bot-platform/fragment`、`POST /admin/bot-platform/panel`（`{action: add|remove|toggle|persona|priority|assign, userId, …}`）。

> 修改 `js/dist/admin.js` 或 `locale/*.yml` 后需重编译前端资产，以站点运行用户执行：
>
> ```bash
> php flarum cache:clear
> ```
>
> 资产属主与执行用户不一致时会静默保留旧文件——先 `rm public/assets/admin*.js` 再编译，或改用 `php flarum tinker` 调用 `flarum.assets.admin` 定向编译（不会触发 formatter 缓存重建，见 §11 排障）。

### 8.4 后台导航独立分组

机器人相关扩展在侧边栏独立成组（排在「功能」之前）：`composer.json` 的 `extra.flarum-extension.category` 写 `"bot"` 即可；`admin.js` 在 `extend` 阶段注册 `app.extensionCategories.bot = 35` 并兜底改写自身 category，分组标题取 locale `core.admin.nav.categories.bot`。

其他扩展兜底归类：`flarum.extensions['lcoy-bot-platform'].registerBotExtension('your-ext-id')`（`app.data` 未就绪时延后到 `extend` 阶段），另暴露 `botCategory`。

---

## 9. 设置项

| 键 | 默认 | 说明 |
|---|---|---|
| `lcoy-bot-platform.tick.enabled` | `true` | tick 总开关；关闭后不规划不入队，但仍保留卡死记录清扫（事件/手动触发不受此开关影响） |
| `lcoy-bot-platform.tick.frequency` | `minute` | `minute`/`5min`/`10min`/`15min`/`30min`/`hour` |
| `lcoy-bot-platform.dispatch.concurrency` | `4` | 共享子进程池并发数（1..16）；每波领取量自动取 `4 × 并发数` |
| `lcoy-bot-platform.runs.retention_days` | `30` | 终态记录保留天数 |
| `lcoy-bot-platform.stale.minutes` | `120` | 卡死清扫阈值（分钟） |
| `lcoy-bot-platform.events.ignore_bot_actors` | `true` | 忽略机器人自己触发的事件 |
| `lcoy-bot-platform.group_id` | — | Bot 分组 ID（自动创建/写入） |
| `lcoy-bot-platform.terms.synced` | — | FoF Terms 同步标记：首次补偿后写入最近条款指纹，条款变更时刷新，用于让后续启动零查询跳过 |

> 任务的 cron 粒度不得粗于 tick 频率：tick=15 分钟而任务 `*/5 * * * *` 时，只有落在 tick 时刻的实例会执行。

---

## 10. 扩展生态规范

新扩展的数据先按三条泳道分流：

```
任务怎么跑（管理员意图）      → task_config JSON + getConfigSchema()
跑的过程与结果状态            → lcoy_bot_task_runs（平台唯一真相，禁自建运行表）
业务产物（摘要/签到/流水…）
  ├─ 无需回看历史             → 不建表，执行时调用 BotAction
  └─ 需独立查询/分页/行级增长  → 扩展自建表（下方六条）
```

**自建表六条纪律**：

1. **命名**：`lcoy_<扩展名>_<领域复数>`（如 `lcoy_digest_summaries`）。`lcoy_bot_*` 平台保留，禁止占用。
2. **必备列**：

```php
$table->increments('id');
$table->unsignedInteger('bot_user_id');   // 业务键
$table->string('status', 20);             // 短字符串枚举，不用 int 魔数
$table->text('detail')->nullable();       // 大文本/JSON 放这里
$table->timestamps();
$table->index(['bot_user_id', 'created_at'], 'lcoy_xxx_bot_time');
```

3. **只存业务键，不外键平台表**：不要外键 `task_run_id`（运行记录会被修剪，外键悬挂或连锁删业务数据）；不建物理外键（Flarum 惯例），靠应用层 + 索引。
4. **不往平台表加列**：新维度进自己表。
5. **迁移**：放扩展自己的 `migrations/`；`down` 必须可逆（`dropIfExists`），谁建谁删。
6. **零新权限、零新运行概念**：不注册自有权限（`getRequiredCapabilities()` + 原生分组权限）；照常注册 `BotTaskType`。

**何时才动平台表**：跨机器人运维查询变痛时（`task_config` 是 JSON 无法索引），再把最常查字段提升为列/索引表；之前不为想象规模加结构。

### 10.1 主动适配与第三方适配如何协调

平台主动适配（内置 Provider）与第三方扩展适配**共用同一契约、同一注册表、同一权限与审计链路**，不是两套机制：

| 关注点 | 约定 |
|---|---|
| 动作命名 | `扩展id:资源.动作`，全局唯一、1..100 字符；`core:` / `lcoy:` / `bot-platform:` 为平台核心保留前缀，仅内置 Provider 可注册；面向上游扩展的适配用上游前缀（`tags:`、`likes:`、`messages:`、`byobu:`），第三方自己的动作用自身扩展 ID 前缀 |
| 优先级 | 内置适配以 `priority = 0` 注册为基线；第三方 `Extend\BotActions::add()` 默认 `priority = 100`，同名即显式覆盖内置（记 warning，目录 `provider` 显示实际提供者）；同优先级重名启动即 fail-fast 抛 `RuntimeException`，绝不静默覆盖 |
| 坏插件隔离 | Provider 构造失败、名称非法、占用保留前缀只跳过自身并记 warning；`describe()` 抛错不进入目录；bot-platform 未启用时第三方注册零副作用 |
| 兼容旧 API | `BotAction` 41 个强类型方法永久保留；主动适配迁为内置 Provider 时旧方法内部可委托，任务代码不破；跨扩展动作互通（任务/Provider 均可调用任意已注册动作） |
| 权限与审计 | 所有 Provider 必须经 `$actor` 走原生 API/Gate，`capabilities` 只做无参预检；调用结果与错误统一进入平台运行记录与日志，重试语义一致 |
| 契约演进 | `Lcoy\BotPlatform\Contracts` 只增不删；描述符字段只增；`input` schema 未知类型平台放行由扩展自校验；`ActionContext` 只增可选字段 |

实施节奏：**第一期已完成**契约 + 注册表 + `Extend\BotActions` + `action()` + 目录 API；**第二期已完成** tags/likes/messages/byobu 主动适配迁为 `priority = 0` 内置 Provider（22 个动作，旧方法保留且逻辑不变，`BotActionProvider` 支持一个类注册多动作）；**第三期待做**通用动作任务与面板动作目录。详见 API.md §6.4 / §6.6。

---

## 11. 运维与排查

### 看失败原因

```bash
curl -s -H "Authorization: Token <admin>" \
  "https://your-forum/api/bot-platform/runs?status=failed" | jq '.rows[] | {taskKey, status, attempts, error}'
```

| 错误信息 | 含义与处理 |
|---|---|
| `权限不足：机器人账号「x」…缺少…能力「reply」` | 后台权限页给 `Bots` 授权，或取消该任务分配 |
| `运行卡在「pending」超过 N 分钟…` | 队列无 worker 或 worker 崩溃；检查 `php flarum queue:work` |
| `未找到任务类型 "x"` | 提供该任务的扩展被禁用/移除 |
| `用户 #x 不是已注册的机器人账号` / `…已被管理员禁用` | 账号被注销或停用（状态 `skipped`） |
| `[403]` / `[404]` / `[422]` / `[429]` | BotAction 透传的 API 错误：权限 / 目标不存在 / 校验 / 限流（见 API.md §5） |
| `Job is incomplete class: ...BotDrainJob` | 常驻 worker 自动加载器过期：`php flarum queue:restart` |

### 后台 500：`Cannot assign __PHP_Incomplete_Class to ... Formatter::$renderer`

formatter 的编译结果在 `storage/cache`（键 `flarum.formatter`）与 `storage/formatter/Renderer_*.php` 两处。二者由**不同用户**生成或条目比类文件旧时，反序列化得到残缺对象直接 500——常见成因是用非站点运行用户执行过 `php flarum cache:clear`。

```bash
sudo -u www php flarum cache:clear     # 必须用站点运行用户（宝塔/lnmp 一般是 www）
# 条目属主不对、站点用户覆盖不了时：整体轮换目录后让站点重建
mv storage/cache storage/cache.stale.$(date +%s) && mkdir -m 777 storage/cache
curl -s -o /dev/null http://your-forum/
```

`public/assets/*.js` 属主不对时编译会静默保留旧文件（JS 改动不生效），同样以站点用户重编译。

### tick 不产生任务

依次检查：`schedule:list | grep bot-platform` → 系统 crontab 是否跑 `schedule:run` → `tick.enabled` → 机器人 `is_enabled` → `task_config` 是否含目标 key → 任务是否有 `getSchedule()`（纯事件任务不进 tick）→ `php flarum bot-platform:tick --dry-run` 看规划。

### 日志

```bash
grep -h "bot-platform" storage/logs/*.log | tail -20   # demo-noop 每次执行写一行
```

---

## 12. 设计决策

1. **不为机器人另建用户系统**：机器人就是普通用户，后台、用户列表、权限页照常管理。
2. **不绕过授权**：执行前走 `User::can()` → `Gate` → `Policy`/分组权限；拒绝即失败并记录可读原因。
3. **唯一索引做幂等**：不依赖缓存锁，任何数据库驱动成立；并发 tick 与重复投递被数据库拒绝。
4. **队列 payload 只放引用**：统一 `BotDrainJob` 不携带任务数据；完整上下文（仅标量/嵌套标量数组）落在 `lcoy_bot_task_runs.context`，Drain 按 ID 重建后交给执行器或独立子进程，避免长驻 worker 持有陈旧模型与重复序列化。
5. **注册表解耦**：触发层只认识 `TaskTypeRegistry`，核心零业务依赖。
6. **tick 轻薄**：停机恢复只补最新实例；计划计算 O(1)。
7. **失败分级**：权限拒绝终态；异常可重试；账号禁用 `skipped`。
8. **每次内部 API 请求使用 actor 副本**：防止扩展序列化器给 actor 挂上计算属性、在后续保存时被当作列写回（实测 fof/upload + byobu 触发过）。
9. **单 worker 即可并发**：所有触发收敛为一个幂等 Drain Job，从库里统一领取可执行运行 + 共享子进程池；`concurrency` 可调，多起 worker 也能横向扩展（条件 UPDATE 原子领取，不重复执行）。
10. **事件监听绝不拖垮请求**：事件规划全过程捕获异常、日志通道失败也吞掉；平台故障只影响机器人任务。信封字段由平台覆盖，`buildContext()` 无法伪造身份或配置。

---

## 13. 测试

```bash
cd vendor/lcoy/bot-platform
php ../../bin/phpunit
```

全部用例使用内存 SQLite 与替身，不触碰论坛数据库。覆盖：任务注册与 key 冲突、cron 规划（含停机只补最新与当刻不重复）、事件入队与防级联（含信封覆盖与异常隔离）、原子占用/状态流转/清扫/修剪、能力守卫真实 Gate 链路、统一 Drain（单条内联、多条共享池按权重、重试上限、权限拒绝、禁用跳过、并发领取不重复）、payload 仅标量、上下文标量校验、权重归一化、触发入队与失败释放、机器人注册防线与分组自动维护、运行统计。

---

## 14. 待核对项

1. **事件类名**：`Flarum\Post\Event\Posted`、`Flarum\Discussion\Event\Started`（2.x 命名）；若沿用 1.x 语义需改。
2. **发帖入口**：2.x 无 `PostReply` 命令类，发帖在 `Flarum\Api\Resource\PostResource`，故统一走站内 JSON:API。
3. **调度 API**：`Extend\Console::schedule()` 回调签名与 `everyMinute()` 等已按 2.1.0 核对。
4. **队列失败钩子**：历史 `BotTaskJob`/`BotTaskBatchJob` 的 `failed(?Throwable)` 为 Laravel worker 约定入口；已确认 `Flarum\Queue\AbstractJob` 未覆盖。统一 Drain 的任务级重试由运行记录 `attempts` 控制。
5. **管理前端**：设置页与面板均无构建链，由手写 `js/dist/admin.js` 通过 `flarum.reg` + `Extend.Admin` 声明；若 Flarum 改变 `flarum.extensions[...] = module.exports` 装载约定需同步调整。

---

## 15. 目录结构

```
lcoy/bot-platform/
├── composer.json
├── extend.php                     # 扩展器装配：命令行、调度、事件、设置、路由
├── js/dist/admin.js               # 手写 Admin 模块：设置分区、面板入口、导航分组
├── locale/{en,zh-Hans}.yml        # 后台文案
├── migrations/                    # 平台表、Bot 分组、索引与权重迁移
├── views/admin/panel.blade.php    # 编排面板片段（内嵌 admin，原生 DnD）
├── src/
│   ├── BotPlatformServiceProvider.php
│   ├── Bot/                       # BotAccount、BotAccountService、BotGroupService、BotRegistrar
│   ├── Action/                    # BotAction（传输/查询/扩展动作）、BotActionFailed、BotActionRegistry、ActionInputValidator
│   │   ├── Concerns/              # 动作域 trait：内容、标签、私信、私密讨论
│   │   └── Builtin/               # 内置动作 Provider（按扩展分子目录：Tags / Likes / Messages / Byobu）
│   ├── Contracts/                 # 扩展契约：BotActionHandler、BotActionProvider、ActionContext
│   ├── Task/                      # 任务契约、注册表、来源解析、NoopTask
│   ├── Extend/                    # 注册扩展点：BotTaskTypes、BotActions
│   ├── Schedule/SchedulePlanner.php
│   ├── Console/                   # TickCommand、TickSchedule、PruneCommand、RunTaskCommand
│   ├── Event/                     # EventPlanner 与核心监听器
│   ├── Job/                       # BotDrainJob、BotTaskJob/BotTaskBatchJob（历史兼容）、RefreshesWorkerCaches
│   ├── Run/                       # TaskRun、RunManager、TaskExecutor、TaskPoolRunner、TriggerDispatcher、RunStats、DispatchResult
│   ├── Capability/                # CapabilityGuard、CapabilityDenied
│   └── Admin/                     # 管理 API 与面板控制器、Json 响应
└── tests/                         # 单元测试（SQLite 内存库）
```
