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

namespace Lcoy\BotPlatform\Task;

use Flarum\Post\Event\Posted;
use Flarum\User\User;
use Psr\Log\LoggerInterface;

/**
 * 内置示例任务：零外部依赖的「No-op + 日志」。
 *
 * 同时演示两种触发方式（cron + 事件），核心不包含任何真实业务行为；
 * 默认不对任何机器人启用——管理员需要在某个机器人的 task_config 里
 * 显式加上 "demo-noop" 才会运行。execute() 只写一行日志，是测试与
 * 文档演示的样板，也可作为新任务类型的起手模板。
 */
class NoopTask extends AbstractBotTaskType
{
    public function __construct(
        private readonly LoggerInterface $log,
    ) {
    }

    public function getKey(): string
    {
        return 'demo-noop';
    }

    public function getLabel(): string
    {
        return '演示任务：Noop';
    }

    public function getRequiredCapabilities(): array
    {
        // 只读日志、不产生任何论坛动作：无需任何能力。
        return [];
    }

    public function getSchedule(): ?string
    {
        // 每 15 分钟一个实例；演示 cron 触发路径。
        return '*/15 * * * *';
    }

    public function getEvents(): array
    {
        // 演示事件触发路径：订阅新帖发布（Flarum 2.x 的事件名是 Posted）。
        return [Posted::class];
    }

    public function getConfigSchema(): array
    {
        return [
            'message' => [
                'type' => 'string',
                'required' => false,
                'default' => '',
                'description' => '附加到日志里的自定义文本。',
            ],
        ];
    }

    /**
     * 事件触发时的标量上下文：目标对象即帖子。
     * 只做纯属性读取——监听器里的这段代码运行在 HTTP 请求进程中。
     */
    public function buildContext(object $event): array
    {
        if ($event instanceof Posted) {
            return [
                'target_id' => (int) $event->post->id,
                'post_id' => (int) $event->post->id,
                'discussion_id' => (int) $event->post->discussion_id,
                'post_user_id' => (int) $event->post->user_id,
            ];
        }

        return [];
    }

    public function validateContext(array $context): ?string
    {
        $message = $context['config']['message'] ?? '';

        if (isset($message) && ! is_string($message)) {
            return '配置 message 必须是字符串。';
        }

        return null;
    }

    /**
     * 实际执行：以机器人账号为 actor。本任务不产生论坛动作，
     * 但签名与契约对所有任务一致——真实任务应通过 Flarum 命令总线
     * （以 $actor 为 actor）完成发帖/回复等操作。
     */
    public function execute(array $context, User $actor): void
    {
        $this->log->info(sprintf(
            '[bot-platform] demo-noop 执行：actor=%s(#%d) trigger=%s%s',
            $actor->username,
            $actor->id,
            (string) ($context['trigger'] ?? 'unknown'),
            isset($context['config']['message']) && $context['config']['message'] !== ''
                ? ' message="'.(string) $context['config']['message'].'"'
                : '',
        ));
    }
}
