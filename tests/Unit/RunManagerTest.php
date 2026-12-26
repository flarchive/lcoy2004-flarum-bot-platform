<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Carbon\Carbon;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskRun;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Psr\Log\NullLogger;

/**
 * 验收 5 + 7 —— 幂等/占用与状态流转：同一 dedupe_key 不并发重复执行；
 * running → success / failed 的每次转移都落库；清扫与修剪按时间窗工作。
 */
final class RunManagerTest extends DatabaseTestCase
{
    private RunManager $runs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runs = new RunManager(new NullLogger());
    }

    public function test_claim_is_atomic_and_idempotent(): void
    {
        $first = $this->runs->claim('fake', 7, 'fake|7|2026-01-01 12:10', ['trigger' => 'cron']);

        self::assertNotNull($first);
        self::assertTrue($first->exists);
        self::assertSame(TaskRun::STATUS_PENDING, $first->status);

        // 相同 dedupe_key 的第二次占用撞唯一索引：返回 null。
        self::assertNull($this->runs->claim('fake', 7, 'fake|7|2026-01-01 12:10'));
        self::assertNull($this->runs->claim('fake', 7, 'fake|7|2026-01-01 12:10'));

        // 仍是那一行。
        self::assertSame(1, TaskRun::query()->count());

        // 不同 dedupe_key（不同实例/机器人）互不影响。
        self::assertNotNull($this->runs->claim('fake', 8, 'fake|8|2026-01-01 12:10'));
    }

    public function test_record_skipped_is_terminal_and_deduplicated(): void
    {
        $run = $this->runs->recordSkipped(
            'fake',
            7,
            'fake|7|missed',
            '错过定时窗口，按默认策略跳过。',
            ['trigger' => 'cron'],
            ['task_key' => 'fake', 'bot_user_id' => 7, 'dedupe_key' => 'fake|7|missed'],
        );

        self::assertNotNull($run);
        self::assertSame(TaskRun::STATUS_SKIPPED, $run->status);
        self::assertTrue($run->isFinal());
        self::assertNotNull($run->claimed_at);
        self::assertNotNull($run->finished_at);
        self::assertStringContainsString('错过定时窗口', (string) $run->error);

        // 同一 dedupe_key 不重复记录。
        self::assertNull($this->runs->recordSkipped('fake', 7, 'fake|7|missed', '重复'));
        self::assertSame(1, TaskRun::query()->count());
    }

    public function test_active_run_returns_only_pending_or_running_of_same_task_and_bot(): void
    {
        self::assertNull($this->runs->activeRun('fake', 7));

        $run = $this->runs->claim('fake', 7, 'active-1');
        self::assertSame($run->id, $this->runs->activeRun('fake', 7)?->id);
        self::assertNull($this->runs->activeRun('fake', 8));
        self::assertNull($this->runs->activeRun('other', 7));

        $this->runs->markRunning($run, 1);
        self::assertSame($run->id, $this->runs->activeRun('fake', 7)?->id);

        $this->runs->markSuccess($run);
        self::assertNull($this->runs->activeRun('fake', 7), '终态不再视为占用中');
    }

    public function test_release_claim_allows_retriggering(): void
    {
        $run = $this->runs->claim('fake', 7, 'fake|7|occ-1');

        $this->runs->releaseClaim($run, '入队失败');

        // 释放后同一键可以重新占用（下一窗口补跑）。
        $again = $this->runs->claim('fake', 7, 'fake|7|occ-1');

        self::assertNotNull($again);
        self::assertNotSame($run->id, $again->id);
    }

    public function test_full_success_flow(): void
    {
        $run = $this->runs->claim('fake', 7, 'k1');

        $this->runs->markRunning($run, 1);
        self::assertSame(TaskRun::STATUS_RUNNING, $run->status);
        self::assertSame(1, $run->attempts);
        self::assertNotNull($run->started_at);

        $this->runs->markSuccess($run);
        self::assertSame(TaskRun::STATUS_SUCCESS, $run->status);
        self::assertTrue($run->isFinal());
        self::assertFalse($run->isExecutable());
        self::assertNull($run->error);
    }

    public function test_retry_flow_returns_pending_until_terminal_failed(): void
    {
        $run = $this->runs->claim('fake', 7, 'k2');

        // 第一次尝试失败：回到 pending（可重试），原因可读。
        $this->runs->markRunning($run, 1);
        $this->runs->markAttemptFailed($run, 'RuntimeException: 第一次失败');

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_PENDING, $run->status);
        self::assertSame(1, $run->attempts);
        self::assertStringContainsString('第一次失败', (string) $run->error);

        // 下一波 Drain / 队列重试（第二次尝试）仍可执行。
        self::assertTrue($run->isExecutable());

        $this->runs->markRunning($run, 2);
        $this->runs->markFailed($run, '重试耗尽：最终失败');

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertTrue($run->isFinal());
        self::assertSame(2, $run->attempts);
    }

    public function test_begin_attempt_is_atomic_against_concurrent_claim(): void
    {
        $run = $this->runs->claim('fake', 7, 'atomic');

        // 第一个 Drain 抢占成功。
        self::assertTrue($this->runs->beginAttempt($run, 1));

        $fresh = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_RUNNING, $fresh->status);
        self::assertSame(1, $fresh->attempts);

        // 另一个 Drain 手里仍是旧的 pending 快照：条件 UPDATE 失败。
        self::assertFalse($this->runs->beginAttempt($run, 1));
        self::assertSame(1, (int) TaskRun::find($run->id)->attempts);
    }

    public function test_fail_if_exhausted_only_touches_pending_rows(): void
    {
        $pending = $this->runs->claim('fake', 7, 'exhausted-pending');
        $pending->status = TaskRun::STATUS_PENDING;
        $pending->attempts = 3;
        $pending->error = '最后一次失败';
        $pending->save();

        $running = $this->runs->claim('fake', 8, 'exhausted-running');
        $running->status = TaskRun::STATUS_RUNNING;
        $running->attempts = 3;
        $running->save();

        self::assertTrue($this->runs->failIfExhausted($pending, 3, (string) $pending->error));
        self::assertFalse($this->runs->failIfExhausted($running, 3, '不应改写执行中的行'));

        self::assertSame(TaskRun::STATUS_FAILED, TaskRun::find($pending->id)->status);
        self::assertSame(TaskRun::STATUS_RUNNING, TaskRun::find($running->id)->status);
    }

    public function test_mark_skipped_is_final_but_not_failure(): void
    {
        $run = $this->runs->claim('fake', 7, 'k3');

        $this->runs->markSkipped($run, '机器人账号已被管理员禁用。');

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_SKIPPED, $run->status);
        self::assertTrue($run->isFinal());
        self::assertStringContainsString('禁用', (string) $run->error);
    }

    public function test_sweeper_marks_stale_runs_failed(): void
    {
        $stale = $this->runs->claim('fake', 7, 'stale');
        $fresh = $this->runs->claim('fake', 7, 'fresh');

        // 把 stale 行的 updated_at 拨回 3 小时前（越过 120 分钟阈值）。
        TaskRun::query()
            ->whereKey($stale->id)
            ->update(['updated_at' => Carbon::now()->subHours(3)]);

        $swept = $this->runs->sweepStale(120);

        self::assertSame(1, $swept);

        $stale = TaskRun::find($stale->id);
        self::assertSame(TaskRun::STATUS_FAILED, $stale->status);
        self::assertStringContainsString('worker 崩溃', (string) $stale->error);

        $fresh = TaskRun::find($fresh->id);
        self::assertSame(TaskRun::STATUS_PENDING, $fresh->status, '新鲜行不受影响');
    }

    public function test_prune_only_removes_finished_rows(): void
    {
        $old = $this->runs->claim('fake', 7, 'old');
        $this->runs->markSuccess($old);
        TaskRun::query()->whereKey($old->id)->update(['updated_at' => Carbon::now()->subDays(60)]);

        $active = $this->runs->claim('fake', 7, 'active');
        TaskRun::query()->whereKey($active->id)->update(['updated_at' => Carbon::now()->subDays(60)]);

        $deleted = $this->runs->pruneFinished(30);

        self::assertSame(1, $deleted);
        self::assertSame(1, TaskRun::query()->count());
        self::assertNotNull(TaskRun::find($active->id));
    }

    public function test_long_dedupe_key_is_hashed_deterministically(): void
    {
        $raw = str_repeat('k', 400);

        $first = $this->runs->claim('fake', 7, $raw);

        self::assertNotNull($first);
        self::assertStringStartsWith('sha256:', (string) $first->dedupe_key);
        self::assertSame(71, strlen((string) $first->dedupe_key));

        // 同一超长原始键仍映射到同一 dedupe_key，去重语义不变。
        self::assertNull($this->runs->claim('fake', 7, $raw));
        self::assertSame(1, TaskRun::query()->count());

        // 不同原始键不冲突。
        self::assertNotNull($this->runs->claim('fake', 7, $raw.'x'));
    }

    public function test_terminal_state_is_not_overwritten_by_late_transition(): void
    {
        $run = $this->runs->claim('fake', 7, 'late');
        $this->runs->markRunning($run, 1);
        $this->runs->markFailed($run, '已被清扫');

        // 迟到的子进程结果不能把终态改回 success/pending。
        self::assertFalse($this->runs->markSuccess($run));
        self::assertFalse($this->runs->markAttemptFailed($run, '迟到的失败'));

        $fresh = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $fresh->status);
        self::assertStringContainsString('已被清扫', (string) $fresh->error);
    }

    public function test_prune_finished_deletes_in_chunks(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $old = $this->runs->claim('fake', 7, 'chunk-'.$i);
            $this->runs->markSuccess($old);
            TaskRun::query()->whereKey($old->id)->update(['updated_at' => Carbon::now()->subDays(60)]);
        }

        $fresh = $this->runs->claim('fake', 7, 'chunk-fresh');
        $this->runs->markSuccess($fresh);

        // 每批 2 条：需多批才能删完 5 条历史记录，且不能漏删/误删。
        $deleted = $this->runs->pruneFinished(30, null, 2);

        self::assertSame(5, $deleted);
        self::assertSame(1, TaskRun::query()->count());
        self::assertNotNull(TaskRun::find($fresh->id));
    }
}
