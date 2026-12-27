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

namespace Lcoy\BotPlatform\Job;

use Flarum\Queue\AbstractJob;
use Illuminate\Contracts\Container\Container;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskExecutor;
use Lcoy\BotPlatform\Run\TaskPoolRunner;
use Lcoy\BotPlatform\Run\TaskRun;

/**
 * 携带显式任务清单的批次 Job（早期的分块并发模型，现由 BotDrainJob 取代，
 * 仅保留给 `BotTaskType::createJob()` 的旧调用方与兼容测试）。
 *
 * 新代码请依赖统一 Drain Job：它从数据库领取任务，单 worker 也能稳定并发。
 */
class BotTaskBatchJob extends AbstractJob
{
    use RefreshesWorkerCaches;

    /** 默认并发子进程数（可由后台设置 dispatch.concurrency 覆盖，1..16）。 */
    public const CONCURRENCY = BotDrainJob::CONCURRENCY_DEFAULT;

    public const CONCURRENCY_MIN = BotDrainJob::CONCURRENCY_MIN;

    public const CONCURRENCY_MAX = BotDrainJob::CONCURRENCY_MAX;

    /** 单个任务子进程的执行上限（秒）。 */
    public const CHILD_TIMEOUT = TaskPoolRunner::CHILD_TIMEOUT;

    public int $tries = 3;

    public int $timeout = 1800;

    /** 本批次实际使用的并发子进程数（标量入载荷，worker 无需读设置）。 */
    public int $concurrency = self::CONCURRENCY;

    /**
     * @param array<int, array{task_key: string, bot_user_id: int, run_id: int, priority?: int, context: array<string, mixed>}> $items
     * @param int|null $concurrency 并发子进程上限；null 用默认值，越界自动收敛
     */
    public function __construct(public array $items, ?int $concurrency = null)
    {
        // PHP 8 的 usort 是稳定排序：同权重保持原触发顺序。
        usort($this->items, static function (array $a, array $b): int {
            return (int) ($b['priority'] ?? BotAccount::WEIGHT_DEFAULT) <=> (int) ($a['priority'] ?? BotAccount::WEIGHT_DEFAULT);
        });

        if ($concurrency !== null) {
            $this->concurrency = max(self::CONCURRENCY_MIN, min(self::CONCURRENCY_MAX, $concurrency));
        }

        parent::__construct();
    }

    public function handle(Container $container): void
    {
        $this->forgetStaleCaches($container);

        $runIds = array_map(static fn (array $item): int => (int) ($item['run_id'] ?? 0), $this->items);

        // 重试时已终态的任务直接跳过，不再为它们启动子进程。
        $executable = TaskRun::query()
            ->whereIn('id', $runIds)
            ->get()
            ->filter(static fn (TaskRun $run): bool => $run->isExecutable())
            ->keyBy('id');

        $items = array_values(array_filter(
            $this->items,
            static fn (array $item): bool => $executable->has((int) ($item['run_id'] ?? 0)),
        ));

        if ($items === []) {
            return;
        }

        if (count($items) === 1) {
            // 只剩一个任务：直接在当前进程执行，省去子进程启动开销。
            $failure = $container->make(TaskExecutor::class)->run($items[0], (int) $this->attempts());

            if ($failure !== null) {
                throw $failure;
            }

            return;
        }

        $failures = $container->make(TaskPoolRunner::class)->run($items, $this->concurrency, (int) $this->attempts());

        if ($failures > 0) {
            throw new \RuntimeException(sprintf(
                '批处理中有 %d 个机器人任务执行失败（或子进程异常），已记录原因并等待队列重试。',
                $failures,
            ));
        }
    }

    /**
     * 队列终局失败钩子：重试耗尽后把仍未终态的运行记录落为 failed。
     * 单任务失败原因优先保留子进程/执行器写入的具体错误。
     */
    public function failed(?\Throwable $e = null): void
    {
        $runs = resolve(RunManager::class);
        $runIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) ($item['run_id'] ?? 0),
            $this->items,
        )));
        $byId = TaskRun::query()
            ->whereIn('id', $runIds)
            ->get()
            ->keyBy('id');

        foreach ($this->items as $item) {
            $run = $byId->get((int) ($item['run_id'] ?? 0));

            if (! $run instanceof TaskRun || $run->isFinal()) {
                continue;
            }

            $reason = is_string($run->error) && $run->error !== ''
                ? (string) $run->error
                : TaskExecutor::renderError($e);

            $runs->markFailed($run, $reason);
        }
    }
}
