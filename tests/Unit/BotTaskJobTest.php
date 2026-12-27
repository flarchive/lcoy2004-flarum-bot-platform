<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\Access\Gate;
use Flarum\User\User;
use Illuminate\Container\Container;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Capability\CapabilityGuard;
use Lcoy\BotPlatform\Job\BotTaskJob;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskRun;
use Lcoy\BotPlatform\Task\NoopTask;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Lcoy\BotPlatform\Tests\Support\ArraySettings;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use Psr\Log\NullLogger;

/**
 * 验收 4 + 7 —— 端到端 Job 行为：权限拒绝失败且可读（不重试）；
 * 执行异常交还队列重试并记录尝试次数；重试耗尽 failed() 落终态；
 * 成功路径写入 success；机器人被禁用走 skipped。
 */
final class BotTaskJobTest extends DatabaseTestCase
{
    private Container $container;

    private RunManager $runs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runs = new RunManager(new NullLogger());

        $this->container = new Container();
        $this->container->instance(RunManager::class, $this->runs);
        $this->container->instance(CapabilityGuard::class, new CapabilityGuard());
        $this->container->instance(BotAccountService::class, new BotAccountService());
        $this->container->instance(ArraySettings::class, new ArraySettings());

        // BotTaskJob::failed() 通过 Flarum 的 resolve()（全局容器实例）
        // 解析 RunManager——worker 反序列化后调用该钩子时不注入容器。
        // 把全局实例指到测试容器，failed() 的断言路径即可运行。
        \Illuminate\Container\Container::setInstance($this->container);
        $this->container->instance(\Psr\Log\LoggerInterface::class, new NullLogger());
    }

    protected function tearDown(): void
    {
        // 恢复为全允许 Gate，避免污染同进程的其他用例。
        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [CapabilityGuardTestAllowPolicy::class],
        ]));

        parent::tearDown();
    }

    public function test_success_path_writes_success_status(): void
    {
        $bot = $this->makeBot(7, true, ['demo-noop' => ['message' => '完成']]);
        $this->bindRegistry(new NoopTask(new NullLogger()));

        $run = $this->runs->claim('demo-noop', $bot->user_id, 'k-success');
        $job = $this->job('demo-noop', $bot->user_id, $run);

        $job->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_SUCCESS, $run->status);
        self::assertNull($run->error);
        self::assertNotNull($run->started_at);
        self::assertNotNull($run->finished_at);
    }

    public function test_capability_denied_fails_with_readable_error_and_no_retry(): void
    {
        $bot = $this->makeBot(7, true, ['needs-reply' => []]);

        // 真实授权链路：全拒绝 Gate。
        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [DenyEverything::class],
        ]));

        $task = new class extends FakeTask {
            public function getKey(): string
            {
                return 'needs-reply';
            }

            public function getRequiredCapabilities(): array
            {
                return ['reply'];
            }
        };

        $this->bindRegistry($task);

        $run = $this->runs->claim('needs-reply', $bot->user_id, 'k-denied');
        $job = $this->job('needs-reply', $bot->user_id, $run);

        // 权限被拒：Job 吞掉异常并移除自身（不再重试），记录可读错误。
        $job->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertStringContainsString('权限不足', (string) $run->error);
        self::assertStringContainsString('reply', (string) $run->error);
        self::assertEmpty(FakeTask::$executed, '被拒时绝不能执行任务');

        // 终态后重复投递：幂等直接返回，不再触碰状态。
        $job->handle($this->container);
        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
    }

    public function test_execution_error_is_retried_then_marked_terminal(): void
    {
        $bot = $this->makeBot(7, true, ['flaky' => []]);

        $task = new class extends FakeTask {
            public function getKey(): string
            {
                return 'flaky';
            }
        };
        $task->throw = true;

        $this->bindRegistry($task);

        $run = $this->runs->claim('flaky', $bot->user_id, 'k-flaky');
        $job = $this->job('flaky', $bot->user_id, $run);

        // 模拟底层队列 Job：attempts() 每次投递自增（worker 行为）。
        $underlying = $this->fakeQueueJob();
        $job->setJob($underlying);

        // 第一次尝试：异常抛回队列（可重试），行回到 pending。
        try {
            $job->handle($this->container);
            self::fail('执行异常必须抛回队列');
        } catch (\RuntimeException) {
            // 期望路径。
        }

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_PENDING, $run->status);
        self::assertSame(1, $run->attempts);
        self::assertStringContainsString('故意失败', (string) $run->error);

        // 第二次尝试（队列重投）：attempts 累计。
        try {
            $job->handle($this->container);
            self::fail();
        } catch (\RuntimeException) {
        }

        $run = TaskRun::find($run->id);
        self::assertSame(2, $run->attempts);

        // 重试耗尽：worker 调 failed() → 终态 failed。
        $job->failed(new \RuntimeException('FakeTask 故意失败'));

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertTrue($run->isFinal());
        self::assertNotNull($run->finished_at);
    }

    public function test_batch_job_with_single_item_runs_inline(): void
    {
        $bot = $this->makeBot(7, true, ['demo-noop' => []]);
        $this->bindRegistry(new NoopTask(new NullLogger()));

        $run = $this->runs->claim('demo-noop', 7, 'k-batch-single');
        $job = new \Lcoy\BotPlatform\Job\BotTaskBatchJob([[
            'task_key' => 'demo-noop',
            'bot_user_id' => 7,
            'run_id' => (int) $run->id,
            'priority' => \Lcoy\BotPlatform\Bot\BotAccount::WEIGHT_DEFAULT,
            'context' => [
                'task_key' => 'demo-noop',
                'bot_user_id' => 7,
                'run_id' => (int) $run->id,
                'config' => [],
            ],
        ]]);

        $job->handle($this->container);

        self::assertSame(TaskRun::STATUS_SUCCESS, TaskRun::find($run->id)->status);
    }

    public function test_disabled_bot_account_is_skipped_with_reason(): void
    {
        $bot = $this->makeBot(7, false, ['demo-noop' => []]);
        $this->bindRegistry(new NoopTask(new NullLogger()));

        $run = $this->runs->claim('demo-noop', $bot->user_id, 'k-skip');
        $job = $this->job('demo-noop', $bot->user_id, $run);

        $job->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_SKIPPED, $run->status);
        self::assertStringContainsString('禁用', (string) $run->error);
    }

    public function test_unknown_task_type_fails_with_readable_error(): void
    {
        $bot = $this->makeBot(7, true, ['ghost' => []]);
        // 注册表里没有任何任务：模拟提供任务的扩展被移除。
        $this->bindRegistry(new NoopTask(new NullLogger()));

        $run = $this->runs->claim('ghost', $bot->user_id, 'k-ghost');
        $job = $this->job('ghost', $bot->user_id, $run);

        $job->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertStringContainsString('未找到任务类型', (string) $run->error);
    }

    private function bindRegistry(FakeTask|NoopTask $task): void
    {
        $this->container->instance(
            TaskTypeRegistry::class,
            new TaskTypeRegistry([$task::class], fn (): object => $task),
        );
    }

    /**
     * 最小化的底层队列 Job 替身：每次 handle() 前调用一次 attempts()，
     * 计数自增，模拟 worker 的第 N 次投递。
     */
    private function fakeQueueJob(): \Illuminate\Contracts\Queue\Job
    {
        return new class implements \Illuminate\Contracts\Queue\Job {
            public int $count = 0;

            public function uuid(): string
            {
                return 'test-uuid';
            }

            public function getJobId(): mixed
            {
                return 'test-job';
            }

            public function payload(): array
            {
                return [];
            }

            public function fire(): void
            {
            }

            public function release($delay = 0): void
            {
            }

            public function isReleased(): bool
            {
                return false;
            }

            public function delete(): void
            {
            }

            public function isDeleted(): bool
            {
                return false;
            }

            public function isDeletedOrReleased(): bool
            {
                return false;
            }

            public function attempts(): int
            {
                return ++$this->count;
            }

            public function hasFailed(): bool
            {
                return false;
            }

            public function markAsFailed(): void
            {
            }

            public function fail($e = null): void
            {
            }

            public function maxTries(): ?int
            {
                return null;
            }

            public function maxExceptions(): ?int
            {
                return null;
            }

            public function timeout(): ?int
            {
                return null;
            }

            public function retryUntil(): ?\DateTimeInterface
            {
                return null;
            }

            public function getName(): string
            {
                return 'test-job';
            }

            public function resolveName(): string
            {
                return 'test-job';
            }

            public function resolveQueuedJobClass(): string
            {
                return '';
            }

            public function getConnectionName(): string
            {
                return 'spy';
            }

            public function getQueue(): string
            {
                return 'default';
            }

            public function getRawBody(): string
            {
                return '';
            }
        };
    }

    private function job(string $taskKey, int $botUserId, TaskRun $run): BotTaskJob
    {
        return new BotTaskJob($taskKey, $botUserId, (int) $run->id, [
            'task_key' => $taskKey,
            'bot_user_id' => $botUserId,
            'run_id' => (int) $run->id,
            'config' => [],
        ]);
    }
}

final class DenyEverything extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceDeny();
    }
}

final class CapabilityGuardTestAllowPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceAllow();
    }
}
