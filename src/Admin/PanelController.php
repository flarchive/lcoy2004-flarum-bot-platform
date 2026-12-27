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

namespace Lcoy\BotPlatform\Admin;

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\View\Factory;
use Laminas\Diactoros\Response;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Bot\BotGroupService;
use Lcoy\BotPlatform\Job\BotDrainJob;
use Lcoy\BotPlatform\Run\RunStats;
use Lcoy\BotPlatform\Task\TaskSourceResolver;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 后台「机器人编排」面板的服务端片段。
 *
 * 面板内嵌在 admin SPA 的扩展设置页里（`?tab=panel`），由前端组件
 * 经 fetch 拉取本片段并挂载，不再单开页面。片段只含标记、数据与
 * 初始化脚本（无 html/head/body）；样式/脚本拆为独立缓存资源，样式
 * 全部限定在 .BpRoot 作用域内，不会污染 Flarum 后台自身样式。
 *
 * 交互（拖拽）用浏览器原生 HTML5 Drag & Drop 实现，零构建依赖。
 * 数据读写全部经由 admin 应用的会话与 CSRF 校验（见 PanelActionController）。
 * 页面骨架（任务池、机器人列表、设置摘要、统计摘要）服务端渲染；
 * 「运行记录」由前端经 /api/bot-platform/runs 按需分页拉取。
 */
class PanelController extends AdminController
{
    public function __construct(
        private readonly Factory $view,
        private readonly TaskTypeRegistry $registry,
        private readonly TaskSourceResolver $sources,
        private readonly BotGroupService $groups,
        private readonly BotAccountService $bots,
        private readonly SettingsRepositoryInterface $settings,
        private readonly RunStats $stats,
        private readonly UrlGenerator $url,
    ) {
    }

    protected function handleAsAdmin(ServerRequestInterface $request): ResponseInterface
    {
        $accounts = $this->accounts();
        $tasks = $this->tasks();
        $adminPath = self::pathOf($this->url, 'admin', '/admin');
        $apiPath = self::pathOf($this->url, 'api', '/api');

        $html = $this->view->make('lcoy-bot-platform::admin.panel', [
            'csrfToken' => (string) $request->getAttribute('session')->token(),
            'tasks' => $tasks,
            'tags' => $this->tasksNeedTags($tasks) ? $this->tagOptions() : [],
            'accounts' => $accounts,
            // 由站点路由配置推导根相对路径，兼容子目录部署与自定义 admin/api 路径。
            'panelEndpoint' => $adminPath.'/bot-platform/panel',
            'runEndpoint' => $apiPath.'/bot-platform/run',
            'runsEndpoint' => $apiPath.'/bot-platform/runs',
            'panelAssetCss' => $apiPath.'/bot-platform/asset/css',
            'panelAssetJs' => $apiPath.'/bot-platform/asset/js',
            'panelCssVersion' => PanelAssets::version(PanelAssets::CSS),
            'panelJsVersion' => PanelAssets::version(PanelAssets::JS),
            'settings' => $this->settings(),
            // 复用上面已查出的账号列表统计规模，避免重复查询 bot_accounts。
            'stats' => $this->stats->snapshot([
                'total' => count($accounts),
                'enabled' => count(array_filter(
                    $accounts,
                    static fn (array $account): bool => (bool) $account['isEnabled'],
                )),
            ]),
        ])->render();

        $response = new Response();
        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            // 面板反映实时状态，避免浏览器缓存旧数据。
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * 取某路由集合根地址的 path 部分（以 / 开头、无尾斜杠）。
     *
     * 供面板片段（拼端点）与旧地址重定向（拼 admin 根路径）共用，
     * 统一兼容子目录部署与自定义 admin/api 路径。
     */
    public static function pathOf(UrlGenerator $url, string $collection, string $fallback): string
    {
        $path = parse_url($url->to($collection)->base(), PHP_URL_PATH);

        return is_string($path) && $path !== '' ? rtrim($path, '/') : $fallback;
    }

    /**
     * 任务池：注册表里全部任务类型（含其他扩展经 BotTaskTypes 注册的）。
     * 按显示名排序，保证刷新后顺序稳定。
     *
     * @return array<int, array<string, mixed>>
     */
    private function tasks(): array
    {
        $items = [];

        foreach ($this->registry->descriptors() as $descriptor) {
            $items[] = [
                'key' => $descriptor['key'],
                'label' => $descriptor['label'],
                'schedule' => $descriptor['schedule'],
                'events' => $descriptor['events'],
                'capabilities' => $descriptor['requiredCapabilities'],
                'provider' => $descriptor['provider'],
                // 来源扩展：界面用它回答「扩展是否成功加载」。
                'source' => $this->sources->resolve($descriptor['provider']),
                'schema' => $descriptor['configSchema'],
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $items;
    }

    /**
     * 是否有任务声明了标签类字段（type 为 tag / tags）：没有就不查标签表，
     * 避免未使用标签的站点产生无意义查询。
     *
     * @param array<int, array<string, mixed>> $tasks
     */
    private function tasksNeedTags(array $tasks): bool
    {
        foreach ($tasks as $task) {
            $schema = is_array($task['schema'] ?? null) ? $task['schema'] : [];

            foreach ($schema as $field) {
                $type = is_array($field) ? ($field['type'] ?? '') : '';

                if ($type === 'tag' || $type === 'tags') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 读取论坛标签供面板的标签选择器使用（id / 名称 / slug / 颜色 / 层级）。
     * 仅在 flarum/tags 可用时读取；任何异常返回空数组，面板退化为
     * 「无标签可选」提示而不影响其他任务类型。
     *
     * @return array<int, array<string, mixed>>
     */
    private function tagOptions(): array
    {
        if (! class_exists(\Flarum\Tags\Tag::class)) {
            return [];
        }

        try {
            $rows = \Flarum\Tags\Tag::query()
                ->orderBy('position')
                ->orderBy('id')
                ->get([
                    'id',
                    'name',
                    'slug',
                    'color',
                    'parent_id',
                    'position',
                    'is_hidden',
                    'is_restricted',
                ]);
        } catch (\Throwable) {
            return [];
        }

        $items = [];

        foreach ($rows as $tag) {
            $items[] = [
                'id' => (int) $tag->id,
                'name' => (string) $tag->name,
                'slug' => (string) $tag->slug,
                'color' => (string) ($tag->color ?? ''),
                'parentId' => (int) ($tag->parent_id ?? 0),
                'position' => (int) ($tag->position ?? 0),
                'isHidden' => (bool) ($tag->is_hidden ?? false),
                'isRestricted' => (bool) ($tag->is_restricted ?? false),
            ];
        }

        return $items;
    }

    /**
     * 机器人账号。`tasks` 按 task_config 的键序输出——拖拽排序即写回
     * 这个顺序，因此刷新后仍保持管理员编排的次序。
     *
     * @return array<int, array<string, mixed>>
     */
    private function accounts(): array
    {
        $rows = $this->bots->adminAccounts();

        $items = [];

        foreach ($rows as $row) {
            /** @var BotAccount $row */
            $config = (array) ($row->task_config ?? []);

            $tasks = [];

            foreach ($config as $key => $value) {
                $tasks[] = [
                    'key' => (string) $key,
                    'config' => is_array($value) ? $value : [],
                ];
            }

            $items[] = [
                'userId' => (int) $row->user_id,
                'username' => (string) ($row->getAttribute('username') ?? ('#'.$row->user_id)),
                'isEnabled' => (bool) $row->is_enabled,
                'priority' => $row->weight(),
                'persona' => (string) ($row->persona ?? ''),
                'tasks' => $tasks,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        // 分组缺失时自动补齐（迁移通常已经建好，这里是幂等兜底）。
        $group = $this->groups->ensure();

        return [
            'tickEnabled' => (bool) $this->settings->get('lcoy-bot-platform.tick.enabled', true),
            'tickFrequency' => (string) $this->settings->get('lcoy-bot-platform.tick.frequency', 'minute'),
            'retentionDays' => (int) $this->settings->get('lcoy-bot-platform.runs.retention_days', 30),
            'staleMinutes' => (int) $this->settings->get('lcoy-bot-platform.stale.minutes', 120),
            'ignoreBotActors' => (bool) $this->settings->get('lcoy-bot-platform.events.ignore_bot_actors', true),
            'concurrency' => BotDrainJob::clampSetting(
                $this->settings,
                BotDrainJob::CONCURRENCY_KEY,
                BotDrainJob::CONCURRENCY_DEFAULT,
                BotDrainJob::CONCURRENCY_MIN,
                BotDrainJob::CONCURRENCY_MAX,
            ),
            'groupId' => (int) $group->id,
            'groupName' => $group->name_singular,
        ];
    }
}
