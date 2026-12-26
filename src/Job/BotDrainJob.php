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
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskExecutor;
use Lcoy\BotPlatform\Run\TaskPoolRunner;
use Lcoy\BotPlatform\Run\TaskRun;

/**
 * 统一 Drain Job：所有触发（cron/事件/手动）只负责 claim 运行记录并排入本
 * Job；本 Job 从数据库领取「待执行/可重试」的运行，交给共享并发池执行。
 *
 * 为什么这样设计：单个 `php flarum queue:work` 一次只处理一个 Job。如果把
 * 每次触发的任务拆成多个小 Job，多来源的任务（尤其是单机器人事件）会被
 * 单 worker 串行化。Drain Job 把「任务从队列 Job 中解耦出来」——谁触发
 * 不重要，worker 每跑一次 Drain 都会把所有可执行运行一起抓出来，按机器人
 * 权重排序后以最多 `dispatch.concurrency` 个子进程并发执行，因此单 worker
 * 也能稳定吃满并发；处理完一波回到库里取下一波，直到队列清空或时间预算
 * 用尽（此时再排一个 Drain 接续）。
 *
 * 重试：每条运行记录自带 attempts。Drain 用条件 UPDATE 原子领取 pending
 * 行（置 running、attempts+1，即使子进程启动失败也已计数）；执行失败
 * 回到 pending 由下一波重试，子进程异常/超时由 TaskPoolRunner 记为本次
 * 尝试失败。attempts 达到 MAX_ATTEMPTS 时由 Drain 落为终态 failed
 * （保留最后一次可读错误）。原子领取保证多 worker 也不会重复执行同一条。
 */
class BotDrainJob extends AbstractJob
{
    use RefreshesWorkerCaches;

    public const CONCURRENCY_KEY = 'lcoy-bot-platform.dispatch.concurrency';

    public const CONCURRENCY_DEFAULT = 4;

    public const CONCURRENCY_MIN = 1;

    public const CONCURRENCY_MAX = 16;

    /** 单个任务的最大尝试次数（含首次）。 */
    public const MAX_ATTEMPTS = 3;

    /**
     * 每波领取量 = 并发数 × 该倍率：单波最坏耗时 ≈ 4 × 子进程超时（300s）
     * = 1200s，确保一个波次不会超过 Drain 的 1500s 时间预算和 1800s Job 超时。
     * 避免子进程普遍卡满 300s 时整条 Drain 被 worker 杀掉，
     * 导致未开始的任务长时间停留在 running。
     */
    private const MAX_ITEMS_PER_CONCURRENCY = 4;

    /** 单次 Drain 的时间预算（秒）：留出余量避免撞上 Job 的 1800 秒超时。 */
    private const TIME_BUDGET = 1500;

    public int $tries = 3;

    public int $timeout = 1800;

    /**
     * 读取整数设置并收敛到 [min, max]（执行与面板回显共用同一口径）。
     */
    public static function clampSetting(
        SettingsRepositoryInterface $settings,
        string $key,
        int $default,
        int $min,
        int $max,
    ): int {
        return max($min, min($max, (int) $settings->get($key, $default)));
    }

    public function handle(Container $container): void
    {
        $this->forgetStaleCaches($container);

        $settings = $container->make(SettingsRepositoryInterface::class);
        $concurrency = self::clampSetting(
            $settings,
            self::CONCURRENCY_KEY,
            self::CONCURRENCY_DEFAULT,
            self::CONCURRENCY_MIN,
            self::CONCURRENCY_MAX,
        );

        $runs = $container->make(RunManager::class);
        $executor = $container->make(TaskExecutor::class);
        $deadline = microtime(true) + self::TIME_BUDGET;
        // 每波领取量由并发数推导，保证单波耗时有上界。
        $waveLimit = $concurrency * self::MAX_ITEMS_PER_CONCURRENCY;

        while (microtime(true) < $deadline) {
            $items = $this->nextItems($runs, $waveLimit);

            if ($items === []) {
                return;
            }

            if (count($items) === 1) {
                // 只有一个任务：在当前进程内联执行，省去子进程启动开销。
                $executor->run($items[0], (int) $items[0]['attempt']);
            } else {
                $container->make(TaskPoolRunner::class)->run($items, $concurrency);
            }

            $this->finalizeExhausted($runs, $items);
        }

        // 时间预算用尽仍有积压：再排一个 Drain 接续处理。
        if ($this->hasExecutable()) {
            $container->make(Queue::class)->push(new self());
        }
    }

    /**
     * 领取下一波可执行运行（按机器人权重降序、同权重按 id 升序）。
     *
     * 只领取 pending 行，并通过 RunManager::beginAttempt 做条件 UPDATE
     * 原子抢占：并发 Drain（多个 worker）只有一个能拿走同一条运行。
     * 顺手把 attempts 已用尽的 pending 残留落终态；若整批都被抢占/收尾，
     * 继续查下一批直到拿到可执行记录或没有 pending。
     *
     * @return array<int, array<string, mixed>>
     */
    private function nextItems(RunManager $runs, int $limit): array
    {
        while (true) {
            $rows = TaskRun::query()
                ->leftJoin(
                    BotAccount::TABLE,
                    BotAccount::TABLE.'.user_id',
                    '=',
                    TaskRun::TABLE.'.bot_user_id',
                )
                ->where(TaskRun::TABLE.'.status', TaskRun::STATUS_PENDING)
                ->orderByDesc(BotAccount::TABLE.'.priority')
                ->orderBy(TaskRun::TABLE.'.id')
                ->limit($limit)
                // 只取领取所需列：payload 是诊断摘要，列表领取不必读大 JSON 列。
                ->get([
                    TaskRun::TABLE.'.id',
                    TaskRun::TABLE.'.task_key',
                    TaskRun::TABLE.'.bot_user_id',
                    TaskRun::TABLE.'.status',
                    TaskRun::TABLE.'.dedupe_key',
                    TaskRun::TABLE.'.started_at',
                    TaskRun::TABLE.'.attempts',
                    TaskRun::TABLE.'.error',
                    TaskRun::TABLE.'.context',
                ]);

            if ($rows->isEmpty()) {
                return [];
            }

            $items = [];

            foreach ($rows as $run) {
                /** @var TaskRun $run */
                $attempt = (int) $run->attempts + 1;

                if ($attempt > self::MAX_ATTEMPTS) {
                    $runs->failIfExhausted($run, self::MAX_ATTEMPTS, $this->exhaustedReason($run));
                    continue;
                }

                // 原子领取：即使子进程启动失败/被杀，attempts 与 started_at 也已落库。
                if (! $runs->beginAttempt($run, $attempt)) {
                    // 已被其他并发 Drain 抢走：跳过，不重复执行。
                    continue;
                }

                $context = is_array($run->context) ? $run->context : [];

                $items[] = [
                    'task_key' => (string) $run->task_key,
                    'bot_user_id' => (int) $run->bot_user_id,
                    'run_id' => (int) $run->id,
                    'attempt' => $attempt,
                    'context' => array_merge($context, [
                        'task_key' => (string) $run->task_key,
                        'bot_user_id' => (int) $run->bot_user_id,
                        'run_id' => (int) $run->id,
                        'dedupe_key' => (string) $run->dedupe_key,
                    ]),
                ];
            }

            if ($items !== []) {
                return $items;
            }

            // 本批全是重试耗尽或已被抢占的记录：继续查下一批。
        }
    }

    /**
     * 本波执行结束后，把 attempts 已用尽且仍为 pending 的记录落为 failed。
     * running 行可能正被其他 worker 执行，绝不抢改。
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function finalizeExhausted(RunManager $runs, array $items): void
    {
        // 本波未到最大尝试次数的任务不可能耗尽：省去 SELECT。
        $ids = [];

        foreach ($items as $item) {
            if ((int) ($item['attempt'] ?? 0) >= self::MAX_ATTEMPTS) {
                $ids[] = (int) ($item['run_id'] ?? 0);
            }
        }

        if ($ids === []) {
            return;
        }

        // 一次查询取回候选行（只取收尾所需列），避免逐条 find 的 N 次查询。
        $byId = TaskRun::query()
            ->whereIn('id', $ids)
            ->get(['id', 'status', 'attempts', 'error'])
            ->keyBy('id');

        foreach ($byId as $run) {
            /** @var TaskRun $run */
            if ($run->status !== TaskRun::STATUS_PENDING || (int) $run->attempts < self::MAX_ATTEMPTS) {
                continue;
            }

            $runs->failIfExhausted($run, self::MAX_ATTEMPTS, $this->exhaustedReason($run));
        }
    }

    private function exhaustedReason(TaskRun $run): string
    {
        $error = $run->error;

        return is_string($error) && $error !== ''
            ? $error
            : sprintf('任务连续尝试 %d 次仍未成功，已标记为失败。', self::MAX_ATTEMPTS);
    }

    private function hasExecutable(): bool
    {
        return TaskRun::query()
            ->where('status', TaskRun::STATUS_PENDING)
            ->exists();
    }
}
