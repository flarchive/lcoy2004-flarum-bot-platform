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

use Lcoy\BotPlatform\Job\BotTaskJob;

/**
 * BotTaskType 的保守默认实现。
 *
 * 绝大多数任务类型只需实现：getKey/getLabel/getRequiredCapabilities/
 * getSchedule/getEvents/getConfigSchema，以及（事件驱动时）buildContext
 * 和 execute。去重键、信封校验、Job 封装等通用逻辑都在这里。
 */
abstract class AbstractBotTaskType implements BotTaskType
{
    public function createJob(array $context): BotTaskJob
    {
        // 信封字段由平台注入（见 BotTaskJob 的属性说明）。
        return new BotTaskJob(
            (string) ($context['task_key'] ?? $this->getKey()),
            (int) ($context['bot_user_id'] ?? 0),
            (int) ($context['run_id'] ?? 0),
            $context,
        );
    }

    public function validateContext(array $context): ?string
    {
        // 信封字段由平台保证；任务自身配置的校验交给子类按需覆盖。
        return null;
    }

    public function getEvents(): array
    {
        return [];
    }

    /**
     * cron-only 任务无需事件上下文；事件驱动任务必须覆盖本方法，
     * 从事件对象提取标量（纯属性读取，禁止重量级查询）。
     */
    public function buildContext(object $event): array
    {
        return [];
    }

    public function capabilityArguments(string $ability, array $context): mixed
    {
        return null;
    }

    /**
     * 事件实例的默认去重键：任务 key + 机器人 + 事件名 + 目标 ID。
     * 语义为「同一机器人对同一目标对象只执行一次」；需要更细粒度
     * （如按天）的任务类型自行覆盖。
     */
    public function dedupeKey(array $context): string
    {
        return implode('|', [
            $this->getKey(),
            (int) ($context['bot_user_id'] ?? 0),
            (string) ($context['event'] ?? 'event'),
            (string) ($context['target_id'] ?? '0'),
        ]);
    }
}
