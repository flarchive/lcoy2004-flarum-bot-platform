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

namespace Lcoy\BotPlatform\Run;

use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Capability\CapabilityDenied;
use Lcoy\BotPlatform\Capability\CapabilityGuard;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;

/**
 * 单个任务实例的执行内核：内联执行（单任务/单条 Drain）与子进程执行
 * （TaskPoolRunner 并发池）共用同一份逻辑，保证授权、状态机与
 * 错误语义完全一致。
 */
class TaskExecutor
{
    public function __construct(
        private readonly RunManager $runs,
        private readonly TaskTypeRegistry $registry,
        private readonly BotAccountService $bots,
        private readonly CapabilityGuard $guard,
    ) {
    }

    /**
     * 执行一个任务实例。
     *
     * @param array{task_key?: mixed, bot_user_id?: mixed, run_id?: mixed, context?: mixed} $item
     *
     * @return \Throwable|null null 表示已终态/成功/不可重试失败；返回异常表示本次可重试失败已记录，可交由队列重试
     */
    public function run(array $item, int $attempt): ?\Throwable
    {
        // 执行期只需要状态机字段，不把大 JSON（context/payload）读进子进程内存。
        $run = TaskRun::query()->find((int) ($item['run_id'] ?? 0), [
            'id',
            'status',
            'attempts',
            'started_at',
        ]);

        if ($run === null || ! $run->isExecutable()) {
            // 记录不存在（被修剪）或已终态（重复投递）：幂等返回。
            return null;
        }

        $taskKey = (string) ($item['task_key'] ?? '');
        $type = $this->registry->get($taskKey);

        if ($type === null) {
            // 任务类型被其扩展卸载/移除：终态失败，可读诊断。
            $this->runs->markFailed($run, sprintf(
                '未找到任务类型 "%s"：提供该任务的扩展可能已被禁用或移除。',
                $taskKey,
            ));

            return null;
        }

        [$actor, $reason] = $this->bots->resolveActor((int) ($item['bot_user_id'] ?? 0));

        if ($actor === null) {
            // 账号层拒绝：不可用是环境状态而非执行错误，终态跳过。
            $this->runs->markSkipped($run, $reason);

            return null;
        }

        $attempt = max(1, $attempt);

        // Drain 已在父进程原子领取过（running 且 attempts 已记），此处只补
        // 历史 Job 直接投递的场景，避免每个任务多一次无意义的 UPDATE。
        if ($run->status !== TaskRun::STATUS_RUNNING || (int) $run->attempts < $attempt) {
            $this->runs->markRunning($run, $attempt);
        }

        $context = is_array($item['context'] ?? null) ? $item['context'] : [];

        try {
            $this->guard->assert($actor, $type, $context);

            $type->execute($context, $actor);

            $this->runs->markSuccess($run);

            return null;
        } catch (CapabilityDenied $e) {
            // 权限拒绝：不会因重试而自愈，终态失败并保留可读原因。
            $this->runs->markFailed($run, $e->getMessage());

            return null;
        } catch (\Throwable $e) {
            // 可重试失败：记录原因并回到 pending，等待下一波 Drain / 队列重试。
            $this->runs->markAttemptFailed($run, self::renderError($e));

            return $e;
        }
    }

    /**
     * 把异常渲染成写进运行记录的可读原因（含异常类与原因链）。
     */
    public static function renderError(?\Throwable $e): string
    {
        if ($e === null) {
            return '任务失败（未知原因，重试耗尽）。';
        }

        $origin = $e->getPrevious();

        $message = sprintf('%s: %s', $e::class, $e->getMessage());

        if ($origin !== null && $origin->getMessage() !== $e->getMessage()) {
            $message .= ' ← '.$origin->getMessage();
        }

        if (mb_strlen($message) > 2000) {
            $message = mb_substr($message, 0, 2000).'…';
        }

        return $message;
    }
}
