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

use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * 运行记录管理器：占用（幂等）、状态机流转、清扫与修剪。
 *
 * 并发安全的核心是数据库唯一约束：claim() 用一条 INSERT 原子占用
 * dedupe_key，撞唯一键返回 null，调用方直接跳过——同一 dedupe_key
 * 不可能被并发或重复占用，任何数据库驱动都成立，不依赖缓存锁。
 */
class RunManager
{
    public function __construct(
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * 原子占用一个触发实例。返回 null 表示该 dedupe_key 已被占用/
     * 执行过（幂等跳过）。
     *
     * @param array<string, mixed>|null $payload 触发摘要（仅诊断用）
     * @param array<string, mixed>|null $context 完整执行上下文（标量/嵌套标量），
     *                                           统一 Drain Job 据此重建任务上下文
     */
    public function claim(
        string $taskKey,
        int $botUserId,
        string $dedupeKey,
        ?array $payload = null,
        ?array $context = null,
    ): ?TaskRun {
        return $this->insertRun(
            $taskKey,
            $botUserId,
            $dedupeKey,
            TaskRun::STATUS_PENDING,
            Carbon::now(),
            null,
            null,
            $payload,
            $context,
        );
    }

    /**
     * 记录一次按调度策略跳过（错过窗口 / 上一轮未结束）的定时触发。
     *
     * 直接以终态 skipped 落库，绕过 pending，Drain 永远不会领取它；
     * dedupe_key 仍受唯一索引保护，重复触发不会产生多条记录。
     */
    public function recordSkipped(
        string $taskKey,
        int $botUserId,
        string $dedupeKey,
        string $reason,
        ?array $payload = null,
        ?array $context = null,
    ): ?TaskRun {
        $now = Carbon::now();

        return $this->insertRun(
            $taskKey,
            $botUserId,
            $dedupeKey,
            TaskRun::STATUS_SKIPPED,
            $now,
            $now,
            $this->truncate($reason),
            $payload,
            $context,
        );
    }

    /**
     * 同一机器人同一任务尚未结束（pending/running）的运行；用于定时触发
     * 的重叠判断。返回最近一条便于在跳过原因里指认。
     */
    public function activeRun(string $taskKey, int $botUserId): ?TaskRun
    {
        return TaskRun::query()
            ->where('task_key', $taskKey)
            ->where('bot_user_id', $botUserId)
            ->whereIn('status', [TaskRun::STATUS_PENDING, TaskRun::STATUS_RUNNING])
            ->orderByDesc('id')
            ->first(['id', 'status']);
    }

    /**
     * 插入一条运行记录；撞 dedupe_key 唯一索引返回 null（幂等跳过）。
     *
     * @param array<string, mixed>|null $payload
     * @param array<string, mixed>|null $context
     */
    private function insertRun(
        string $taskKey,
        int $botUserId,
        string $dedupeKey,
        string $status,
        ?Carbon $claimedAt,
        ?Carbon $finishedAt,
        ?string $error,
        ?array $payload,
        ?array $context,
    ): ?TaskRun {
        try {
            $run = new TaskRun();
            $run->task_key = $taskKey;
            $run->bot_user_id = $botUserId;
            $run->status = $status;
            // 超长键哈希归一：dedupe_key 列限 190 字符，避免严格模式下写入失败；
            // 哈希是确定性的，同一原始键仍得到同一个 dedupe_key。
            $run->dedupe_key = self::normalizeDedupeKey($dedupeKey);
            $run->claimed_at = $claimedAt;
            $run->finished_at = $finishedAt;
            $run->error = $error;
            $run->payload = $payload;
            $run->context = $context;
            $run->save();

            return $run;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * 入队失败时释放占用：删除行，让下一次触发可以重新占用。
     */
    public function releaseClaim(TaskRun $run, string $reason): void
    {
        $run->delete();

        $this->log(sprintf('释放占用 %s：%s', $run->dedupe_key, $reason));
    }

    /**
     * Job 开始执行：running + started_at + 累计尝试次数。
     *
     * started_at 只记录首次开跑：重试不覆盖它，便于按运行记录
     * 计算“从开跑到终态”的真实耗时。
     */
    public function markRunning(TaskRun $run, int $attempt): void
    {
        $run->status = TaskRun::STATUS_RUNNING;
        $run->attempts = max($run->attempts, $attempt);
        $run->started_at ??= Carbon::now();
        $run->save();
    }

    /**
     * 原子领取一条待执行运行（Drain 派发前调用）。
     *
     * 只更新仍处于 pending 且 attempts 未被别人推进的行：并发 Drain
     * （多个 queue:work）同时看到同一条 pending 时，只有一个能成功
     * 置为 running，另一个返回 false 并跳过，避免重复执行。
     */
    public function beginAttempt(TaskRun $run, int $attempt): bool
    {
        $now = Carbon::now();

        $affected = TaskRun::query()
            ->whereKey($run->getKey())
            ->where('status', TaskRun::STATUS_PENDING)
            ->where('attempts', (int) $run->attempts)
            ->update([
                'status' => TaskRun::STATUS_RUNNING,
                'attempts' => max(1, $attempt),
                'started_at' => $run->started_at ?? $now,
                'updated_at' => $now,
            ]);

        return $affected > 0;
    }

    /**
     * 重试次数已用尽且仍为 pending 时落终态 failed（条件更新，避免与
     * 其他 worker 刚领取的 running 行冲突）。返回是否真的写入。
     */
    public function failIfExhausted(TaskRun $run, int $maxAttempts, string $reason): bool
    {
        $now = Carbon::now();

        $affected = TaskRun::query()
            ->whereKey($run->getKey())
            ->where('status', TaskRun::STATUS_PENDING)
            ->where('attempts', '>=', $maxAttempts)
            ->update([
                'status' => TaskRun::STATUS_FAILED,
                'error' => $this->truncate($reason),
                'finished_at' => $now,
                'updated_at' => $now,
            ]);

        return $affected > 0;
    }

    public function markSuccess(TaskRun $run): bool
    {
        return $this->transition($run, [
            'status' => TaskRun::STATUS_SUCCESS,
            'error' => null,
            'finished_at' => Carbon::now(),
        ]);
    }

    /**
     * 终态失败（可读原因写进 error，管理员可直接诊断）。
     */
    public function markFailed(TaskRun $run, string $reason): bool
    {
        return $this->transition($run, [
            'status' => TaskRun::STATUS_FAILED,
            'error' => $this->truncate($reason),
            'finished_at' => Carbon::now(),
        ]);
    }

    /**
     * 终态跳过（如机器人被禁用），非失败、不触发告警。
     */
    public function markSkipped(TaskRun $run, string $reason): bool
    {
        return $this->transition($run, [
            'status' => TaskRun::STATUS_SKIPPED,
            'error' => $this->truncate($reason),
            'finished_at' => Carbon::now(),
        ]);
    }

    /**
     * 一次尝试失败：记录原因并回到 pending，等待下一波 Drain（或队列）
     * 重试；attempts 保留用于重试上限判定。终局失败走 markFailed()。
     */
    public function markAttemptFailed(TaskRun $run, string $reason): bool
    {
        return $this->transition($run, [
            'status' => TaskRun::STATUS_PENDING,
            'error' => $this->truncate($reason),
        ]);
    }

    /**
     * 原子状态流转：只更新尚未终态的行（条件 UPDATE），防止迟到的子进程
     * 结果覆盖已被清扫/其他路径写入的终态。返回是否真的写入。
     *
     * @param array<string, mixed> $attributes
     */
    private function transition(TaskRun $run, array $attributes): bool
    {
        $now = Carbon::now();
        $attributes['updated_at'] = $now;

        $affected = TaskRun::query()
            ->whereKey($run->getKey())
            ->whereNotIn('status', TaskRun::FINAL_STATUSES)
            ->update($attributes);

        if ($affected === 0) {
            return false;
        }

        $run->forceFill($attributes)->syncOriginal();

        return true;
    }

    /**
     * 清扫卡死的运行：pending/running 超过 N 分钟未终态（进程崩溃、
     * 队列任务丢失或 worker 被杀）→ 终态 failed，并附可读原因。
     *
     * 每分钟 tick 都会经过这里，因此按状态各发一条条件 UPDATE（共 2 条，
     * 无 SELECT、无逐行 save）；status + updated_at 联合索引（见迁移）保证
     * 没有卡死记录时也是两次索引空扫。
     *
     * @return int 清扫行数
     */
    public function sweepStale(int $minutes, ?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $cutoff = $now->copy()->subMinutes($minutes);
        $total = 0;

        foreach ([TaskRun::STATUS_PENDING, TaskRun::STATUS_RUNNING] as $status) {
            // 显式刷新 updated_at，避免被修剪器立刻当成“更老的记录”处理。
            $total += TaskRun::query()
                ->where('status', $status)
                ->where(TaskRun::TABLE.'.updated_at', '<', $cutoff)
                ->update([
                    'status' => TaskRun::STATUS_FAILED,
                    'error' => sprintf(
                        '运行卡在「%s」超过 %d 分钟，已被平台标记为失败（worker 崩溃或任务丢失）。',
                        $status,
                        $minutes,
                    ),
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        return $total;
    }

    /**
     * 修剪过期的终态运行记录（管理端保留策略）。
     *
     * 分批按 id 删除，避免积压大量历史记录时单条 DELETE 长时间持锁；
     * 每批都是可独立提交的小事务（兼容 SQLite 测试库，不依赖 DELETE LIMIT）。
     *
     * @return int 删除行数
     */
    public function pruneFinished(int $days, ?Carbon $now = null, int $chunkSize = 1000): int
    {
        $now ??= Carbon::now();
        $cutoff = $now->copy()->subDays($days);
        $chunkSize = max(1, $chunkSize);
        $total = 0;

        while (true) {
            $ids = TaskRun::query()
                ->whereIn('status', TaskRun::FINAL_STATUSES)
                ->where(TaskRun::TABLE.'.updated_at', '<', $cutoff)
                ->orderBy(TaskRun::TABLE.'.id')
                ->limit($chunkSize)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                return $total;
            }

            $total += TaskRun::query()->whereIn(TaskRun::TABLE.'.id', $ids)->delete();

            if (count($ids) < $chunkSize) {
                return $total;
            }
        }
    }

    /**
     * @param string $dedupeKey 原始去重键（可能超过列宽）
     * @return string 可直接写入 dedupe_key 列的键（≤190 字符，确定性）
     */
    private static function normalizeDedupeKey(string $dedupeKey): string
    {
        // 190 是 utf8mb4 下仍能安全放进唯一索引的字符数（与迁移一致）。
        if (mb_strlen($dedupeKey) <= 190) {
            return $dedupeKey;
        }

        return 'sha256:'.hash('sha256', $dedupeKey);
    }

    private function truncate(string $reason): string
    {
        return mb_strlen($reason) > 2000 ? mb_substr($reason, 0, 2000).'…' : $reason;
    }

    private function log(string $message): void
    {
        // 极低频路径（入队失败的补偿）。
        $this->log->warning('[bot-platform] '.$message);
    }
}
