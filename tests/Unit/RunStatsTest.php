<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Carbon\Carbon;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\RunStats;
use Lcoy\BotPlatform\Run\TaskRun;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use Psr\Log\NullLogger;

/**
 * 运行统计：滚动窗口按 created_at 聚合，成功率只看已出结果的运行。
 */
final class RunStatsTest extends DatabaseTestCase
{
    public function test_empty_platform_reports_zeroes(): void
    {
        $stats = $this->stats();

        $snapshot = $stats->snapshot();

        self::assertSame(1, $snapshot['tasks'], '注册表里有 1 个任务类型');
        self::assertSame(['total' => 0, 'enabled' => 0], $snapshot['bots']);
        self::assertSame(0, $snapshot['runs']['last24h']['total']);
        self::assertNull($snapshot['successRate7d']);
    }

    public function test_windows_and_success_rate(): void
    {
        $this->makeBot(7, true, null);
        $this->makeBot(8, false, null);

        $runs = new RunManager(new NullLogger());

        $ok1 = $runs->claim('fake', 7, 'ok-1');
        $runs->markSuccess($ok1);

        $ok2 = $runs->claim('fake', 7, 'ok-2');
        $runs->markSuccess($ok2);

        $bad = $runs->claim('fake', 7, 'bad-1');
        $runs->markFailed($bad, '权限不足');

        // 一条 7 天前的成功运行：不计入 last24h，但计入 retained。
        $old = $runs->claim('fake', 8, 'old-1');
        $runs->markSuccess($old);
        TaskRun::query()->whereKey($old->id)->update(['created_at' => Carbon::now()->subDays(3)]);

        $snapshot = $this->stats()->snapshot();

        self::assertSame(['total' => 2, 'enabled' => 1], $snapshot['bots']);

        $day = $snapshot['runs']['last24h'];
        self::assertSame(3, $day['total']);
        self::assertSame(2, $day['success']);
        self::assertSame(1, $day['failed']);
        self::assertSame(0, $day['skipped']);

        $week = $snapshot['runs']['last7d'];
        self::assertSame(4, $week['total'], '7 天窗口包含 3 天前那条');

        self::assertSame(4, $snapshot['runs']['retained']['total']);
        self::assertSame(75.0, $snapshot['successRate7d']);
    }

    public function test_skipped_and_running_do_not_affect_success_rate(): void
    {
        $this->makeBot(7, true, null);

        $runs = new RunManager(new NullLogger());
        $runs->markSkipped($runs->claim('fake', 7, 'skip-1'), '机器人被禁用');

        $running = $runs->claim('fake', 7, 'run-1');
        $runs->markRunning($running, 1);

        $snapshot = $this->stats()->snapshot();

        self::assertSame(2, $snapshot['runs']['last24h']['total']);
        self::assertNull($snapshot['successRate7d'], '没有已出结果的运行时成功率为 null');
    }

    private function stats(): RunStats
    {
        $registry = new TaskTypeRegistry([FakeTask::class], fn (): FakeTask => new FakeTask('fake'));

        return new RunStats($registry, new BotAccountService());
    }
}
