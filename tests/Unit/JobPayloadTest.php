<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Lcoy\BotPlatform\Job\BotTaskBatchJob;
use Lcoy\BotPlatform\Job\BotTaskJob;
use PHPUnit\Framework\TestCase;

/**
 * 验收 6 —— 队列 payload 不含 User（任何模型）序列化：Job 只携带
 * 标量（任务 key、机器人用户 ID、运行记录 ID、标量上下文数组）。
 * 这是队列层的硬约束：模型在 handle() 里重新解析，避免陈旧数据。
 */
final class JobPayloadTest extends TestCase
{
    public function test_payload_contains_only_scalars(): void
    {
        $context = [
            'task_key' => 'demo-noop',
            'bot_user_id' => 7,
            'run_id' => 12,
            'dedupe_key' => 'demo-noop|7|2026-01-01 12:10',
            'occurrence' => '2026-01-01 12:10',
            'config' => ['message' => '你好'],
            'nested' => ['ids' => [1, 2, 3]],
        ];

        $job = new BotTaskJob('demo-noop', 7, 12, $context);

        $payload = serialize($job);

        // 平台自己的类是合法的；Flarum 模型绝不允许出现。
        self::assertStringNotContainsString('Flarum\User\User', $payload);
        self::assertStringNotContainsString('Flarum\User;', $payload);
        self::assertStringNotContainsString('Flarum\Post\Post', $payload);
        self::assertStringNotContainsString('Flarum\Discussion\Discussion', $payload);
        self::assertStringNotContainsString('Lcoy\BotPlatform\Bot\BotAccount', $payload);
        self::assertStringNotContainsString('Lcoy\BotPlatform\Run\TaskRun', $payload);

        // 必须是标量信封 + 标量数组。
        self::assertStringContainsString('demo-noop', $payload);
        self::assertStringContainsString('你好', $payload);

        // 逐属性类型断言。
        self::assertSame('demo-noop', $job->taskKey);
        self::assertSame(7, $job->botUserId);
        self::assertSame(12, $job->runId);
        self::assertIsArray($job->context);
    }

    public function test_round_trip_preserves_scalars(): void
    {
        $job = new BotTaskJob('demo-noop', 7, 12, [
            'trigger' => 'event',
            'event' => 'Flarum\Post\Event\Posted',
            'target_id' => 101,
        ]);

        /** @var BotTaskJob $restored */
        $restored = unserialize(serialize($job));

        self::assertSame($job->taskKey, $restored->taskKey);
        self::assertSame($job->botUserId, $restored->botUserId);
        self::assertSame($job->runId, $restored->runId);
        self::assertSame($job->context, $restored->context);
        self::assertInstanceOf(BotTaskJob::class, $restored);
    }

    public function test_batch_job_payload_contains_only_scalars_and_keeps_priority_order(): void
    {
        $job = new \Lcoy\BotPlatform\Job\BotTaskBatchJob([
            [
                'task_key' => 'demo-noop',
                'bot_user_id' => 7,
                'run_id' => 12,
                'priority' => 30,
                'context' => ['dedupe_key' => 'k', 'config' => ['message' => '你好']],
            ],
            [
                'task_key' => 'demo-noop',
                'bot_user_id' => 8,
                'run_id' => 13,
                'priority' => 90,
                'context' => ['dedupe_key' => 'k2'],
            ],
        ]);

        $payload = serialize($job);

        self::assertStringNotContainsString('Flarum\User\User', $payload);
        self::assertStringNotContainsString('Lcoy\BotPlatform\Run\TaskRun', $payload);

        /** @var \Lcoy\BotPlatform\Job\BotTaskBatchJob $restored */
        $restored = unserialize($payload);

        // 构造时已按权重降序排列：90 在 30 前。
        self::assertSame([8, 7], array_column($restored->items, 'bot_user_id'));
        self::assertSame('k', $restored->items[1]['context']['dedupe_key']);
    }

    public function test_batch_job_clamps_and_serializes_concurrency(): void
    {
        $items = [[
            'task_key' => 'demo-noop',
            'bot_user_id' => 7,
            'run_id' => 12,
            'context' => ['dedupe_key' => 'k'],
        ]];

        // 越界值收敛到上限；显式值随队列载荷传递（worker 无需读设置）。
        $job = new BotTaskBatchJob($items, 99);
        self::assertSame(BotTaskBatchJob::CONCURRENCY_MAX, $job->concurrency);

        /** @var BotTaskBatchJob $restored */
        $restored = unserialize(serialize($job));
        self::assertSame(BotTaskBatchJob::CONCURRENCY_MAX, $restored->concurrency);

        // 缺省保持默认 4。
        self::assertSame(BotTaskBatchJob::CONCURRENCY, (new BotTaskBatchJob($items))->concurrency);
    }
}
