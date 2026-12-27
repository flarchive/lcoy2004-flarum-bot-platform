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

namespace Lcoy\BotPlatform;

use Flarum\Discussion\Event\Started as DiscussionStarted;
use Flarum\Extend;
use Flarum\Post\Event\Posted;
use Lcoy\BotPlatform\Admin\AccountController;
use Lcoy\BotPlatform\Admin\AccountsController;
use Lcoy\BotPlatform\Admin\ActionsController;
use Lcoy\BotPlatform\Admin\ManualRunController;
use Lcoy\BotPlatform\Admin\PanelActionController;
use Lcoy\BotPlatform\Admin\PanelAssetController;
use Lcoy\BotPlatform\Admin\PanelController;
use Lcoy\BotPlatform\Admin\PanelRedirectController;
use Lcoy\BotPlatform\Admin\RunsController;
use Lcoy\BotPlatform\Admin\SettingsController;
use Lcoy\BotPlatform\Admin\StatsController;
use Lcoy\BotPlatform\Admin\TasksController;
use Lcoy\BotPlatform\Console\PruneCommand;
use Lcoy\BotPlatform\Console\RunTaskCommand;
use Lcoy\BotPlatform\Console\TickCommand;
use Lcoy\BotPlatform\Console\TickSchedule;
use Lcoy\BotPlatform\Event\Listener\DiscussionStarted as DiscussionStartedListener;
use Lcoy\BotPlatform\Event\Listener\PolicySaved as PolicySavedListener;
use Lcoy\BotPlatform\Event\Listener\PostPosted as PostPostedListener;
use Lcoy\BotPlatform\Task\NoopTask;

$extenders = [
    // 平台容器绑定：任务类型注册表、机器人账号服务、运行记录管理器。
    (new Extend\ServiceProvider())->register(BotPlatformServiceProvider::class),

    new Extend\Locales(__DIR__.'/locale'),

    // -- 后台（声明式设置 + 拖拽编排面板）------------------------------------
    //
    // js/dist/admin.js 是手写模块（非构建产物）：声明式注册设置项，并在
    // 设置页放一个进入编排面板的按钮。Flarum 会自动把它包成
    // `var module = {}; … flarum.extensions['lcoy-bot-platform'] = module.exports;`，
    // 因此无需 npm/webpack 构建链。
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    // 编排面板使用 Blade 渲染（原生 HTML5 拖拽），需要视图命名空间。
    (new Extend\View())
        ->namespace('lcoy-bot-platform', __DIR__.'/views'),

    // admin 应用自带 RequireAdministrateAbility + CheckCsrfToken，
    // 因此这些路由天然要求管理员会话与 CSRF（POST 用 X-CSRF-Token）。
    //
    // 面板内嵌在 admin SPA 的扩展设置页（`?tab=panel`）：前端组件经
    // GET /admin/bot-platform/fragment 拉取服务端片段并挂载；旧地址
    // /admin/bot-platform 只做兼容重定向，不再单开页面。
    (new Extend\Routes('admin'))
        ->get('/bot-platform', 'lcoy.bot-platform.panel.redirect', PanelRedirectController::class)
        ->get('/bot-platform/fragment', 'lcoy.bot-platform.panel.fragment', PanelController::class)
        ->post('/bot-platform/panel', 'lcoy.bot-platform.panel.action', PanelActionController::class),

    // -- 触发层（时间驱动）---------------------------------------------------
    //
    // tick 只做「判断 + 入队」，不执行任何耗时操作。频率由后台设置
    // lcoy-bot-platform.tick.frequency 决定，TickSchedule 在每次
    // `php flarum schedule:run` 启动时读取最新值并应用到调度事件上；
    // withoutOverlapping 保证同一时刻只有一个 tick 在跑（5 分钟锁过期）。
    // 总开关 lcoy-bot-platform.tick.enabled 在 TickCommand 内部检查，
    // 关闭时只保留卡死记录自愈清扫，不规划、不占用、不入队。
    (new Extend\Console())
        ->command(TickCommand::class)
        ->command(PruneCommand::class)
        ->command(RunTaskCommand::class)
        ->schedule(TickCommand::class, TickSchedule::class)
        ->schedule(
            PruneCommand::class,
            static function (\Illuminate\Console\Scheduling\Event $event): void {
                // 修剪是秒级任务；互斥锁 60 分钟过期，避免进程被强杀后长期阻塞。
                $event->daily()->at('03:30')->withoutOverlapping(60);
            }
        ),

    // -- 触发层（事件驱动）---------------------------------------------------
    //
    // 监听器只做轻量匹配并尽快入队，绝不同步执行任务。框架只订阅
    // 核心（curated）事件集；其他扩展的自有事件可以在自己的 extend.php
    // 中监听后调用 EventPlanner::dispatch() 接入（见 README）。
    //
    // 注意：Flarum 2.x 中核心事件已重命名（1.x 的 PostWasPosted /
    // DiscussionWasStarted 不存在），这里使用 2.x 的实际类名。
    (new Extend\Event())
        ->listen(Posted::class, [PostPostedListener::class, 'handle'])
        ->listen(DiscussionStarted::class, [DiscussionStartedListener::class, 'handle'])
        // FoF Terms 条款新增/更新后自动为全部机器人补接受记录。
        // 用 ::class 常量构造事件名：fof/terms 未安装时也不会触发自动加载。
        ->listen('eloquent.saved: '.\FoF\Terms\Policy::class, [PolicySavedListener::class, 'handle']),

    // 内置示例任务：无外部依赖，默认不对任何机器人启用（需要在机器人
    // 的任务配置里显式开启），用于测试与文档演示。
    //
    // 注意：文件顶部 `use Flarum\Extend;` 让 `Extend\` 前缀指向核心
    // 命名空间，因此平台自己的 Extender 必须写全限定名。
    (new \Lcoy\BotPlatform\Extend\BotTaskTypes())
        ->add(NoopTask::class),

    // -- 后台设置默认值 -------------------------------------------------------
    (new Extend\Settings())
        ->default('lcoy-bot-platform.tick.enabled', true)
        ->default('lcoy-bot-platform.tick.frequency', 'minute')
        ->default('lcoy-bot-platform.runs.retention_days', 30)
        ->default('lcoy-bot-platform.stale.minutes', 120)
        ->default('lcoy-bot-platform.events.ignore_bot_actors', true)
        // 并发与吞吐：共享子进程池并发数（每波领取量按并发数自动推导）。
        ->default('lcoy-bot-platform.dispatch.concurrency', 4),

    // -- 管理 API（全部 admin-only，统一由 AdminController 校验管理员）--------
    (new Extend\Routes('api'))
        // 面板静态资源放 API 路由：admin 应用中间件 DisableBrowserCache 会强制
        // 覆盖 Cache-Control 为 no-store，放在这里才能带版本号长期私有缓存。
        ->get('/bot-platform/asset/{asset}', 'lcoy.bot-platform.panel.asset', PanelAssetController::class)
        ->get('/bot-platform/accounts', 'lcoy.bot-platform.accounts.index', AccountsController::class)
        ->post('/bot-platform/accounts', 'lcoy.bot-platform.accounts.store', AccountsController::class)
        ->delete('/bot-platform/accounts/{userId}', 'lcoy.bot-platform.accounts.delete', AccountController::class)
        ->get('/bot-platform/tasks', 'lcoy.bot-platform.tasks.index', TasksController::class)
        ->get('/bot-platform/actions', 'lcoy.bot-platform.actions.index', ActionsController::class)
        ->get('/bot-platform/runs', 'lcoy.bot-platform.runs.index', RunsController::class)
        ->get('/bot-platform/stats', 'lcoy.bot-platform.stats', StatsController::class)
        ->post('/bot-platform/run', 'lcoy.bot-platform.run', ManualRunController::class)
        ->post('/bot-platform/settings', 'lcoy.bot-platform.settings.store', SettingsController::class),
];

// FoF Anti Spam 的 URL 检测器会把机器人生成的站内目录链接（成百上千条）
// 判定为垃圾外链并置为待审。机器人账号由管理员配置且本身受权限守卫约束，
// 这里只对已注册机器人放行 URL 白名单，不影响普通用户的风控。
if (class_exists(\FoF\AntiSpam\Extend\ContentFilter::class)) {
    $extenders[] = (new \FoF\AntiSpam\Extend\ContentFilter())
        ->allowDomainCallback(static function (\Psr\Http\Message\UriInterface $uri, \Flarum\User\User $user): bool {
            $userId = (int) $user->id;

            if ($userId <= 0) {
                return false;
            }

            // BotAccountService 自带请求/Job 内快照（queue worker 每个 Job 入口
            // 会 flush），目录正文上百条链接只查一次机器人账号；不再在闭包里
            // 另建永久缓存，避免长驻 worker 跨 Job 读到过期的机器人名单。
            return resolve(\Lcoy\BotPlatform\Bot\BotAccountService::class)
                ->isBotUser($userId);
        });
}

return $extenders;
