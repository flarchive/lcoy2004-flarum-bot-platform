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

namespace Lcoy\BotPlatform\Contracts;

use Flarum\User\User;

/**
 * 动作调用的运行上下文（只读）：告诉扩展当前是哪个机器人在什么触发下调用。
 *
 * 任务内通常用 ActionContext::fromTaskContext($actor, $context) 构造；
 * 手动调用 BotAction::action() 时可省略，注册表会自动用 forActor($actor) 兜底。
 */
final class ActionContext
{
    public function __construct(
        public readonly int $botUserId,
        public readonly ?string $taskKey = null,
        public readonly ?int $runId = null,
        public readonly ?string $trigger = null,
    ) {
    }

    /**
     * 仅知道 actor 时的最小上下文。
     */
    public static function forActor(User $actor): self
    {
        return new self((int) $actor->id);
    }

    /**
     * 从任务执行上下文（TaskExecutor 传入的 $context）提取平台字段。
     *
     * @param array<string, mixed> $context
     */
    public static function fromTaskContext(User $actor, array $context): self
    {
        $runId = $context['run_id'] ?? null;

        return new self(
            isset($context['bot_user_id']) && is_numeric($context['bot_user_id'])
                ? (int) $context['bot_user_id']
                : (int) $actor->id,
            isset($context['task_key']) && is_string($context['task_key']) ? $context['task_key'] : null,
            is_numeric($runId) ? (int) $runId : null,
            isset($context['trigger']) && is_string($context['trigger']) ? $context['trigger'] : null,
        );
    }

    /**
     * @return array{botUserId: int, taskKey: ?string, runId: ?int, trigger: ?string}
     */
    public function toArray(): array
    {
        return [
            'botUserId' => $this->botUserId,
            'taskKey' => $this->taskKey,
            'runId' => $this->runId,
            'trigger' => $this->trigger,
        ];
    }
}
