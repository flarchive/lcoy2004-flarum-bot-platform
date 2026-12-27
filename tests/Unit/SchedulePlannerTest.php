<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Carbon\Carbon;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Schedule\SchedulePlanner;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Lcoy\BotPlatform\Tests\Support\FakeTask;

/**
 * 验收 2 —— 调度判断：到期任务被规划，未到期不被规划；tick 延迟时
 * 只取窗口内最后一次到期实例（不积压）。
 */
final class SchedulePlannerTest extends DatabaseTestCase
{
    private const TZ = 'UTC';

    public function test_due_occurrence_is_planned_with_full_context(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => ['message' => 'hi']]);
        $registry = $this->registry('*/10 * * * *');

        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:10:00',
        );

        self::assertCount(1, $triggers);
        self::assertSame('fake', $triggers[0]['type']->getKey());
        self::assertSame(7, $triggers[0]['bot']->user_id);
        self::assertSame('2026-01-01 12:10', $triggers[0]['occurrence']);
        self::assertSame(['message' => 'hi'], $triggers[0]['context']['config']);
        self::assertSame(7, $triggers[0]['context']['bot_user_id']);
        self::assertSame('cron', $triggers[0]['context']['trigger']);
    }

    public function test_not_due_occurrence_is_not_planned(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        $registry = $this->registry('*/10 * * * *');

        // 上次 tick 12:00，现在 12:05：下一个实例 12:10 还没到。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:05:00',
        );

        self::assertSame([], $triggers);
    }

    public function test_delayed_tick_catches_up_with_latest_occurrence_only(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        $registry = $this->registry('*/10 * * * *');

        // 停机 40 分钟后恢复：窗口内 12:10/12:20/12:30/12:40 四个
        // 实例，只补跑最新的 12:40，不向队列倾倒积压。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:40:30',
        );

        self::assertCount(1, $triggers);
        self::assertSame('2026-01-01 12:40', $triggers[0]['occurrence']);
    }

    public function test_occurrence_within_grace_is_not_missed(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        $registry = $this->registry('*/10 * * * *');

        // 12:10 到期，tick 在 12:10:30 才执行（延迟 30 秒，处于 1 分钟宽限内）。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:10:30',
            1,
        );

        self::assertCount(1, $triggers);
        self::assertNull($triggers[0]['skip_reason']);
    }

    public function test_occurrence_beyond_grace_is_marked_skipped_with_reason(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        $registry = $this->registry('0 9 * * *');

        // 09:00 到期，12:00 才恢复 tick：远超 1 分钟宽限，按默认策略跳过。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 08:00:00',
            '2026-01-01 12:00:00',
            1,
        );

        self::assertCount(1, $triggers);
        self::assertSame('2026-01-01 09:00', $triggers[0]['occurrence']);
        self::assertNotNull($triggers[0]['skip_reason']);
        self::assertStringContainsString('错过定时窗口', $triggers[0]['skip_reason']);
        self::assertStringContainsString('2026-01-01 09:00', $triggers[0]['skip_reason']);
        self::assertStringContainsString('180 分钟', $triggers[0]['skip_reason']);
    }

    public function test_occurrence_at_last_tick_is_not_replanned(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        $registry = $this->registry('* * * * *');

        // 上一分钟已经处理过的实例（12:00）不能被重复规划；窗口内没有新实例。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:00:30',
        );

        self::assertSame([], $triggers);

        // 跨过下一分钟（12:01）即规划一次。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:01:05',
        );

        self::assertCount(1, $triggers);
        self::assertSame('2026-01-01 12:01', $triggers[0]['occurrence']);
    }

    public function test_long_downtime_still_plans_only_latest_occurrence(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        $registry = $this->registry('* * * * *');

        // 停机 3 天：只补最近一次，不倾倒积压（旧实现会逐分钟推进 1440 次上限）。
        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-04 12:00:30',
        );

        self::assertCount(1, $triggers);
        self::assertSame('2026-01-04 12:00', $triggers[0]['occurrence']);
    }

    public function test_bots_without_task_subscription_are_skipped(): void
    {
        $subscribed = $this->makeBot(7, true, ['fake' => []]);
        $bystander = $this->makeBot(8, true, ['other' => []]);
        $registry = $this->registry('*/5 * * * *');

        $triggers = $this->plan(
            $registry,
            [$subscribed, $bystander],
            '2026-01-01 12:00:00',
            '2026-01-01 12:05:00',
        );

        self::assertCount(1, $triggers);
        self::assertSame(7, $triggers[0]['bot']->user_id);
    }

    public function test_invalid_cron_is_skipped_without_blocking_other_tasks(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => [], 'bad-cron' => []]);
        $registry = new TaskTypeRegistry(
            [BadCronFixture::class, CronFixture::class],
            static fn (string $class) => $class === BadCronFixture::class
                ? new BadCronFixture()
                : new CronFixture('*/10 * * * *'),
        );

        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:10:00',
        );

        // 坏 cron 只跳过自己，同 tick 里正常的任务照常规划。
        self::assertCount(1, $triggers);
        self::assertSame('fake', $triggers[0]['type']->getKey());
        self::assertSame('2026-01-01 12:10', $triggers[0]['occurrence']);
    }

    public function test_no_scheduled_tasks_yields_nothing(): void
    {
        $bot = $this->makeBot(7, true, ['fake' => []]);
        // 事件驱动任务（无 cron）不参与调度规划。
        $registry = new TaskTypeRegistry(
            [EventOnlyFixture::class],
            static fn (string $class) => new $class(),
        );

        $triggers = $this->plan(
            $registry,
            [$bot],
            '2026-01-01 12:00:00',
            '2026-01-01 12:10:00',
        );

        self::assertSame([], $triggers);
    }

    /**
     * @param array<BotAccount> $bots
     * @return array<int, array{type: mixed, bot: BotAccount, occurrence: string, skip_reason: string|null, context: array<string, mixed>}>
     */
    private function plan(TaskTypeRegistry $registry, array $bots, string $lastTick, string $now, ?int $graceMinutes = null): array
    {
        return (new SchedulePlanner())->plan(
            $registry,
            $bots,
            Carbon::parse($lastTick, self::TZ),
            Carbon::parse($now, self::TZ),
            self::TZ,
            $graceMinutes,
        );
    }

    private function registry(string $cron): TaskTypeRegistry
    {
        return new TaskTypeRegistry(
            [CronFixture::class],
            static fn () => new CronFixture($cron),
        );
    }
}

final class CronFixture extends FakeTask
{
    public function __construct(private readonly string $cron)
    {
    }

    public function getKey(): string
    {
        return 'fake';
    }

    public function getSchedule(): ?string
    {
        return $this->cron;
    }
}

final class EventOnlyFixture extends FakeTask
{
    public function getKey(): string
    {
        return 'event-only';
    }

    public function getEvents(): array
    {
        return [\Flarum\Post\Event\Posted::class];
    }
}

final class BadCronFixture extends FakeTask
{
    public function getKey(): string
    {
        return 'bad-cron';
    }

    public function getSchedule(): ?string
    {
        return 'not a valid cron';
    }
}
