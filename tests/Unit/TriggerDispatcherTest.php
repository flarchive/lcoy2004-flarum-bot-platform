<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Lcoy\BotPlatform\Job\BotDrainJob;
use Lcoy\BotPlatform\Run\DispatchResult;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskRun;
use Lcoy\BotPlatform\Run\TriggerDispatcher;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use Lcoy\BotPlatform\Tests\Support\SpyQueue;
use Psr\Log\NullLogger;

/**
 * 触发入队统一路径：queued / duplicate / invalid 三种结局、上下文入库、
 * 统一排入一个 Drain Job，以及入队失败时释放占用（下一窗口可补跑）。
 */
final class TriggerDispatcherTest extends DatabaseTestCase
{
    public function test_enqueues_after_claiming_and_stores_context(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();
        [$dispatcher, $type] = $this->dispatcher($queue);

        $context = ['task_key' => 'fake', 'bot_user_id' => 7, 'trigger' => 'cron', 'config' => ['a' => 1]];

        $result = $dispatcher->enqueue($type, $bot, $context, 'fake|7|occ-1', ['trigger' => 'cron']);

        self::assertTrue($result->queued());
        self::assertNotNull($result->run);

        // 统一 Drain Job：任务不再随队列载荷携带。
        self::assertCount(1, $queue->pushed);
        self::assertNull($queue->queues[0]);
        self::assertInstanceOf(BotDrainJob::class, $queue->pushed[0]);

        // 占用行带触发摘要与完整执行上下文（供 Drain 重建任务输入）。
        $run = TaskRun::query()->where('dedupe_key', 'fake|7|occ-1')->first();
        self::assertNotNull($run);
        self::assertSame(['trigger' => 'cron'], $run->payload);
        self::assertSame(1, $run->context['config']['a']);
        self::assertSame('fake|7|occ-1', $run->context['dedupe_key']);
        self::assertSame('fake', $run->context['task_key']);
    }

    public function test_multiple_entries_share_one_drain_job(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();
        [$dispatcher, $type] = $this->dispatcher($queue);

        $entries = [];

        for ($i = 1; $i <= 5; $i++) {
            $entries[] = [
                'type' => $type,
                'bot' => $bot,
                'context' => ['task_key' => 'fake', 'bot_user_id' => 7, 'occurrence' => 'occ-'.$i],
                'dedupe_key' => 'fake|7|occ-'.$i,
            ];
        }

        $results = $dispatcher->enqueueBatch($entries);

        foreach ($results as $result) {
            self::assertTrue($result->queued());
        }

        // 不论多少条，只排入一个 Drain Job；任务全部落库等 Drain 领取。
        self::assertCount(1, $queue->pushed);
        self::assertInstanceOf(BotDrainJob::class, $queue->pushed[0]);
        self::assertSame(5, TaskRun::query()->count());
    }

    public function test_batch_push_failure_releases_all_claims(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new class extends SpyQueue {
            public function push($job, $data = '', $queue = null): mixed
            {
                throw new \RuntimeException('队列驱动不可用');
            }
        };
        [$dispatcher, $type] = $this->dispatcher($queue);

        try {
            $dispatcher->enqueueBatch([
                ['type' => $type, 'bot' => $bot, 'context' => ['task_key' => 'fake', 'bot_user_id' => 7], 'dedupe_key' => 'fake|7|a'],
                ['type' => $type, 'bot' => $bot, 'context' => ['task_key' => 'fake', 'bot_user_id' => 7], 'dedupe_key' => 'fake|7|b'],
            ]);
            self::fail('入队失败必须抛回调用方');
        } catch (\RuntimeException $e) {
            self::assertSame('队列驱动不可用', $e->getMessage());
        }

        self::assertSame(0, TaskRun::query()->count(), '本批所有占用都必须释放');
    }

    public function test_cron_trigger_is_skipped_when_previous_run_is_active(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();
        [$dispatcher, $type] = $this->dispatcher($queue);

        $context = ['task_key' => 'fake', 'bot_user_id' => 7, 'trigger' => 'cron'];

        $first = $dispatcher->enqueue($type, $bot, $context, 'fake|7|occ-1');
        $second = $dispatcher->enqueue($type, $bot, $context, 'fake|7|occ-2');

        self::assertTrue($first->queued());
        self::assertSame(DispatchResult::SKIPPED, $second->status);
        self::assertStringContainsString('尚未结束', (string) $second->reason);
        self::assertStringContainsString('#'.$first->run->id, (string) $second->reason);

        // 只排入一次 Drain；第二次以 skipped 终态留痕，不会被领取。
        self::assertCount(1, $queue->pushed);
        self::assertSame(2, TaskRun::query()->count());

        $skipped = TaskRun::query()->where('dedupe_key', 'fake|7|occ-2')->first();
        self::assertNotNull($skipped);
        self::assertSame(TaskRun::STATUS_SKIPPED, $skipped->status);
        self::assertStringContainsString('尚未结束', (string) $skipped->error);
    }

    public function test_non_cron_trigger_is_not_limited_by_overlap_policy(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();
        [$dispatcher, $type] = $this->dispatcher($queue);

        $first = $dispatcher->enqueue(
            $type,
            $bot,
            ['task_key' => 'fake', 'bot_user_id' => 7, 'trigger' => 'cron'],
            'fake|7|cron-1',
        );
        $event = $dispatcher->enqueue(
            $type,
            $bot,
            ['task_key' => 'fake', 'bot_user_id' => 7, 'trigger' => 'event'],
            'fake|7|event-1',
        );

        self::assertTrue($first->queued());
        self::assertTrue($event->queued(), '事件触发不受定时重叠策略约束');
        self::assertCount(2, $queue->pushed);
        self::assertSame(2, TaskRun::query()->count());
    }

    public function test_skip_reason_is_recorded_as_skipped_without_queueing(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();
        [$dispatcher, $type] = $this->dispatcher($queue);

        $results = $dispatcher->enqueueBatch([[
            'type' => $type,
            'bot' => $bot,
            'context' => ['task_key' => 'fake', 'bot_user_id' => 7, 'trigger' => 'cron'],
            'dedupe_key' => 'fake|7|missed',
            'payload' => ['trigger' => 'cron', 'occurrence' => '2026-01-01 09:00'],
            'skip_reason' => '错过定时窗口：应于 2026-01-01 09:00 执行，当前已延迟 180 分钟，按默认策略跳过。',
        ]]);

        self::assertSame(DispatchResult::SKIPPED, $results[0]->status);
        self::assertSame([], $queue->pushed, '错过窗口只记录跳过，不入队');

        $run = TaskRun::query()->where('dedupe_key', 'fake|7|missed')->first();
        self::assertNotNull($run);
        self::assertNotNull($results[0]->run);
        self::assertSame($run->id, $results[0]->run->id);
        self::assertSame(TaskRun::STATUS_SKIPPED, $run->status);
        self::assertNotNull($run->finished_at);
        self::assertStringContainsString('错过定时窗口', (string) $run->error);
        self::assertSame('cron', $run->context['trigger']);
    }

    public function test_duplicate_dedupe_key_is_skipped(): void
    {
        $bot = $this->makeBot(7, true, null);
        [$dispatcher, $type] = $this->dispatcher(new SpyQueue());

        $context = ['task_key' => 'fake', 'bot_user_id' => 7];

        $first = $dispatcher->enqueue($type, $bot, $context, 'fake|7|occ-1');
        $second = $dispatcher->enqueue($type, $bot, $context, 'fake|7|occ-1');

        self::assertTrue($first->queued());
        self::assertSame(DispatchResult::DUPLICATE, $second->status);
        self::assertNull($second->run);
        self::assertSame(1, TaskRun::query()->count());
    }

    public function test_non_scalar_context_is_rejected_without_claim(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();
        [$dispatcher, $type] = $this->dispatcher($queue);

        $result = $dispatcher->enqueue(
            $type,
            $bot,
            ['task_key' => 'fake', 'bot_user_id' => 7, 'config' => ['bad' => new \stdClass()]],
            'fake|7|obj-1',
        );

        self::assertSame(DispatchResult::INVALID, $result->status);
        self::assertStringContainsString('标量', (string) $result->reason);
        self::assertSame([], $queue->pushed);
        self::assertSame(0, TaskRun::query()->count());
    }

    public function test_platform_dedupe_key_overrides_context_value(): void
    {
        $bot = $this->makeBot(7, true, null);
        [$dispatcher, $type] = $this->dispatcher(new SpyQueue());

        $dispatcher->enqueue(
            $type,
            $bot,
            ['task_key' => 'fake', 'bot_user_id' => 7, 'dedupe_key' => 'spoofed'],
            'fake|7|real',
        );

        $run = TaskRun::query()->where('dedupe_key', 'fake|7|real')->first();
        self::assertNotNull($run);
        self::assertSame('fake|7|real', $run->context['dedupe_key']);
    }

    public function test_invalid_context_never_claims(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();

        $type = new class extends FakeTask {
            public function getKey(): string
            {
                return 'picky';
            }

            public function validateContext(array $context): ?string
            {
                return '配置缺失：content 必须是非空字符串。';
            }
        };

        $dispatcher = new TriggerDispatcher(new RunManager(new NullLogger()), $queue);

        $result = $dispatcher->enqueue($type, $bot, ['task_key' => 'picky'], 'picky|7|occ-1');

        self::assertSame(DispatchResult::INVALID, $result->status);
        self::assertSame('配置缺失：content 必须是非空字符串。', $result->reason);
        self::assertSame([], $queue->pushed, '校验失败不能入队');
        self::assertSame(0, TaskRun::query()->count(), '校验失败不能占用');
    }

    public function test_throwing_validate_context_only_invalidates_that_entry(): void
    {
        $bot = $this->makeBot(7, true, null);
        $queue = new SpyQueue();

        $throwing = new class extends FakeTask {
            public function getKey(): string
            {
                return 'throwing';
            }

            public function validateContext(array $context): ?string
            {
                throw new \RuntimeException('扩展校验代码炸了');
            }
        };

        $dispatcher = new TriggerDispatcher(new RunManager(new NullLogger()), $queue);
        $good = new FakeTask('fake');

        $results = $dispatcher->enqueueBatch([
            ['type' => $good, 'bot' => $bot, 'context' => ['task_key' => 'fake', 'bot_user_id' => 7], 'dedupe_key' => 'fake|7|a'],
            ['type' => $throwing, 'bot' => $bot, 'context' => ['task_key' => 'throwing', 'bot_user_id' => 7], 'dedupe_key' => 'throwing|7|a'],
            ['type' => $good, 'bot' => $bot, 'context' => ['task_key' => 'fake', 'bot_user_id' => 7, 'occurrence' => 'b'], 'dedupe_key' => 'fake|7|b'],
        ]);

        self::assertTrue($results[0]->queued());
        self::assertSame(DispatchResult::INVALID, $results[1]->status);
        self::assertStringContainsString('扩展校验代码炸了', (string) $results[1]->reason);
        self::assertTrue($results[2]->queued());

        // 坏条目不影响同批其他条目：已占用的两条照常共享一个 Drain 信号。
        self::assertCount(1, $queue->pushed);
        self::assertSame(2, TaskRun::query()->count());
    }

    public function test_push_failure_releases_claim_and_rethrows(): void
    {
        $bot = $this->makeBot(7, true, null);

        $queue = new class extends SpyQueue {
            public function push($job, $data = '', $queue = null): mixed
            {
                throw new \RuntimeException('队列驱动不可用');
            }
        };

        [$dispatcher, $type] = $this->dispatcher($queue);

        try {
            $dispatcher->enqueue($type, $bot, ['task_key' => 'fake'], 'fake|7|occ-1');
            self::fail('入队失败必须抛回调用方');
        } catch (\RuntimeException $e) {
            self::assertSame('队列驱动不可用', $e->getMessage());
        }

        // 占用被释放：同一 dedupe_key 可重新占用（下一窗口补跑）。
        self::assertSame(0, TaskRun::query()->count());
        self::assertNotNull((new RunManager(new NullLogger()))->claim('fake', 7, 'fake|7|occ-1'));
    }

    /**
     * @return array{0: TriggerDispatcher, 1: FakeTask}
     */
    private function dispatcher(SpyQueue $queue): array
    {
        $type = new FakeTask('fake');
        $dispatcher = new TriggerDispatcher(new RunManager(new NullLogger()), $queue);

        return [$dispatcher, $type];
    }
}
