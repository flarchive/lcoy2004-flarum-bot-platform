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

use Flarum\Foundation\Paths;
use Lcoy\BotPlatform\Console\RunTaskCommand;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

/**
 * 任务并发池：把一组任务条目以最多 $concurrency 个独立 PHP 子进程并发执行。
 *
 * 每个子进程跑隐藏命令 `php flarum bot-platform:run-task`，从 STDIN 读取
 * 单个任务的标量 JSON，执行完把状态写回 TaskRun 并以退出码汇报：
 *   0  成功或终态（执行器已写 record）
 *   75 可重试失败（EXIT_RETRYABLE，执行器已把原因写入 record）
 *   其他 非零 → 视为子进程异常，按本次尝试失败记录
 *
 * 被两个调用方复用：统一 Drain Job（BotDrainJob）与历史批次 Job。
 */
class TaskPoolRunner
{
    /** 单个任务子进程的执行上限（秒）。 */
    public const CHILD_TIMEOUT = 300;

    /** 子进程状态轮询间隔（微秒）：20ms 兼顾低延迟与低 CPU 占用。 */
    private const POLL_INTERVAL_US = 20_000;

    public function __construct(
        private readonly Paths $paths,
        private readonly RunManager $runs,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $items 每项含 run_id/task_key/bot_user_id/context，可选 attempt
     * @param int $concurrency 并发子进程上限
     * @param int $defaultAttempt 条目未显式携带 attempt 时使用
     *
     * @return int 可重试失败 / 子进程异常的条目数
     */
    public function run(array $items, int $concurrency, int $defaultAttempt = 1): int
    {
        $concurrency = max(1, $concurrency);
        $php = PHP_BINARY !== '' ? PHP_BINARY : 'php';
        $base = rtrim((string) $this->paths->base, '/');
        $flarum = $base.'/flarum';

        $pending = array_values($items);
        $pendingCount = count($pending);
        $next = 0;
        /** @var array<int, array{item: array<string, mixed>, process: Process, startedAt: float, timedOut: bool}> $running */
        $running = [];
        $failures = 0;

        while ($next < $pendingCount || $running !== []) {
            while (count($running) < $concurrency && $next < $pendingCount) {
                // 用游标推进代替 array_shift，避免每启动一个子进程就重排整个待执行数组。
                $item = $pending[$next++];
                $attempt = max(1, (int) ($item['attempt'] ?? $defaultAttempt));

                try {
                    $process = $this->spawn($php, $flarum, $base, $item, $attempt);
                } catch (\Throwable $e) {
                    // 子进程启动失败只记本条尝试失败，不拖垮整波其他任务。
                    $this->recordChildFailure($item, '任务执行子进程启动失败：'.$e->getMessage());
                    $failures++;
                    continue;
                }

                $running[] = [
                    'item' => $item,
                    'process' => $process,
                    'startedAt' => microtime(true),
                    'timedOut' => false,
                ];
            }

            $now = microtime(true);
            $finishedAny = false;

            foreach ($running as $index => $entry) {
                $process = $entry['process'];
                $timedOut = false;

                if ($process->isRunning()) {
                    if ($now - $entry['startedAt'] <= self::CHILD_TIMEOUT) {
                        continue;
                    }

                    $process->stop(2);
                    $timedOut = true;
                }

                $exitCode = $process->getExitCode();
                $detail = trim($process->getErrorOutput());

                if ($detail === '') {
                    $detail = trim($process->getOutput());
                }

                unset($running[$index]);
                $finishedAny = true;

                if ($timedOut) {
                    $this->recordChildFailure($entry['item'], sprintf(
                        '任务执行子进程超时（>%d 秒），已中止。',
                        self::CHILD_TIMEOUT,
                    ));
                    $failures++;
                    continue;
                }

                if ($exitCode === 0) {
                    continue;
                }

                if ($exitCode === RunTaskCommand::EXIT_RETRYABLE) {
                    // 子进程已把本次失败原因写入 TaskRun.error，这里只标记需要重试。
                    $failures++;
                    continue;
                }

                $this->recordChildFailure($entry['item'], sprintf(
                    '任务执行子进程异常退出（code=%s）%s',
                    $exitCode === null ? 'null' : (string) $exitCode,
                    $detail === '' ? '' : '：'.mb_substr($detail, -500),
                ));
                $failures++;
            }

            if (! $finishedAny) {
                usleep(self::POLL_INTERVAL_US);
            }
        }

        return $failures;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function spawn(string $php, string $flarum, string $base, array $item, int $attempt): Process
    {
        unset($item['attempt']);

        $payload = json_encode(
            $item + ['attempt' => $attempt],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        if ($payload === false) {
            throw new \RuntimeException('无法序列化任务子进程负载：'.json_last_error_msg());
        }

        $process = new Process([$php, $flarum, RunTaskCommand::NAME], $base);
        $process->setInput($payload);
        // 超时由 CHILD_TIMEOUT 统一控制，避免两套超时互相打断。
        $process->setTimeout(null);
        $process->start();

        return $process;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function recordChildFailure(array $item, string $reason): void
    {
        $run = TaskRun::query()->find((int) ($item['run_id'] ?? 0), ['id', 'status', 'attempts']);

        if ($run === null || ! $run->isExecutable()) {
            return;
        }

        $this->runs->markAttemptFailed($run, $reason);

        try {
            $this->log->error('[bot-platform] '.$reason);
        } catch (\Throwable) {
            // 日志服务不可用时不掩盖主流程。
        }
    }
}
