<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\Access\Gate;
use Flarum\User\User;
use Illuminate\Container\Container;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Capability\CapabilityGuard;
use Lcoy\BotPlatform\Job\BotDrainJob;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskExecutor;
use Lcoy\BotPlatform\Run\TaskPoolRunner;
use Lcoy\BotPlatform\Run\TaskRun;
use Lcoy\BotPlatform\Task\NoopTask;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Lcoy\BotPlatform\Tests\Support\ArraySettings;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 统一 Drain Job：从运行记录领取待执行任务，按权重顺序并发执行；
 * 可重试失败在 Drain 内重试至 MAX_ATTEMPTS 后落终态；权限拒绝终态不重试；
 * 账号禁用 skipped；attempts 已耗尽的残留记录直接落 failed。
 */
final class BotDrainJobTest extends DatabaseTestCase
{
    private Container $container;

    private RunManager $runs;

    private ArraySettings $settings;

    protected function setUp(): void
    {
        parent::setUp();

        FakeTask::$executed = [];

        $this->runs = new RunManager(new NullLogger());
        $this->settings = new ArraySettings();

        $this->container = new Container();
        $this->container->instance(RunManager::class, $this->runs);
        $this->container->instance(CapabilityGuard::class, new CapabilityGuard());
        $this->container->instance(BotAccountService::class, new BotAccountService());
        // 绑定闭包而非实例：RefreshesWorkerCaches 会 forgetInstance，闭包保证仍可重建。
        $this->container->bind(SettingsRepositoryInterface::class, fn () => $this->settings);
        $this->container->instance(LoggerInterface::class, new NullLogger());

        \Illuminate\Container\Container::setInstance($this->container);
    }

    protected function tearDown(): void
    {
        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [DrainAllowPolicy::class],
        ]));

        parent::tearDown();
    }

    public function test_single_pending_run_executes_inline_and_succeeds(): void
    {
        $this->makeBot(7, true, ['demo-noop' => []]);
        $this->bindRegistry(new NoopTask(new NullLogger()));

        $run = $this->claim('demo-noop', 7, [
            'task_key' => 'demo-noop',
            'bot_user_id' => 7,
            'trigger' => 'cron',
            'config' => ['message' => 'hi'],
        ]);

        (new BotDrainJob())->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_SUCCESS, $run->status);
        self::assertSame(1, $run->attempts);
        self::assertNotNull($run->started_at);
        self::assertNotNull($run->finished_at);
    }

    public function test_multiple_runs_share_pool_ordered_by_priority_with_concurrency_setting(): void
    {
        $this->makeBot(8, true, null, 10);   // 低权重
        $this->makeBot(7, true, null, 90);   // 高权重
        $this->bindRegistry(new FakeTask('demo'));
        $this->settings->set(BotDrainJob::CONCURRENCY_KEY, 3);

        $low = $this->claim('demo', 8, ['task_key' => 'demo', 'bot_user_id' => 8, 'config' => []]);
        $high = $this->claim('demo', 7, ['task_key' => 'demo', 'bot_user_id' => 7, 'config' => []]);

        $runner = $this->fakeRunner();
        $this->container->instance(TaskPoolRunner::class, $runner);
        $executor = $this->container->make(TaskExecutor::class);

        $runner->executor = $executor;

        (new BotDrainJob())->handle($this->container);

        // 两个任务合在一次池调用里，并发值来自设置，顺序按机器人权重降序。
        self::assertCount(1, $runner->calls);
        self::assertSame(2, $runner->calls[0]['count']);
        self::assertSame(3, $runner->calls[0]['concurrency']);
        self::assertSame([7, 8], $runner->calls[0]['bot_user_ids']);

        self::assertSame(TaskRun::STATUS_SUCCESS, TaskRun::find($low->id)->status);
        self::assertSame(TaskRun::STATUS_SUCCESS, TaskRun::find($high->id)->status);
    }

    public function test_wave_size_is_capped_by_concurrency_multiplier(): void
    {
        $this->makeBot(7, true, ['demo' => []]);
        $this->bindRegistry(new FakeTask('demo'));
        $this->settings->set(BotDrainJob::CONCURRENCY_KEY, 1);

        for ($i = 1; $i <= 5; $i++) {
            $this->claim('demo', 7, ['task_key' => 'demo', 'bot_user_id' => 7, 'config' => [], 'n' => $i]);
        }

        $runner = $this->fakeRunner();
        $this->container->instance(TaskPoolRunner::class, $runner);
        $runner->executor = $this->container->make(TaskExecutor::class);

        (new BotDrainJob())->handle($this->container);

        // 并发 1 时每波最多领取 4×1=4 条：首波走并发池，剩余 1 条下一波内联。
        self::assertCount(1, $runner->calls);
        self::assertSame(4, $runner->calls[0]['count']);
        self::assertSame(1, $runner->calls[0]['concurrency']);
        self::assertSame(5, TaskRun::query()->where('status', TaskRun::STATUS_SUCCESS)->count());
    }

    public function test_retryable_failure_retries_until_attempts_exhausted(): void
    {
        $this->makeBot(7, true, ['flaky' => []]);
        $task = new FakeTask('flaky');
        $task->throw = true;
        $this->bindRegistry($task);

        $run = $this->claim('flaky', 7, ['task_key' => 'flaky', 'bot_user_id' => 7, 'config' => []]);

        (new BotDrainJob())->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertSame(BotDrainJob::MAX_ATTEMPTS, $run->attempts);
        self::assertStringContainsString('故意失败', (string) $run->error);
        self::assertCount(BotDrainJob::MAX_ATTEMPTS, FakeTask::$executed, '失败后应在 Drain 内重试至上限');
    }

    public function test_capability_denied_is_terminal_without_retry(): void
    {
        $this->makeBot(7, true, ['needs-reply' => []]);

        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [DrainDenyPolicy::class],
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

        $run = $this->claim('needs-reply', 7, ['task_key' => 'needs-reply', 'bot_user_id' => 7, 'config' => []]);

        (new BotDrainJob())->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertSame(1, $run->attempts);
        self::assertStringContainsString('权限不足', (string) $run->error);
        self::assertEmpty(FakeTask::$executed, '权限拒绝时绝不能执行任务');
    }

    public function test_disabled_bot_account_is_skipped(): void
    {
        $this->makeBot(7, false, ['demo' => []]);
        $this->bindRegistry(new FakeTask('demo'));

        $run = $this->claim('demo', 7, ['task_key' => 'demo', 'bot_user_id' => 7, 'config' => []]);

        (new BotDrainJob())->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_SKIPPED, $run->status);
        self::assertStringContainsString('禁用', (string) $run->error);
    }

    public function test_exhausted_attempts_are_failed_without_execution(): void
    {
        $this->makeBot(7, true, ['demo' => []]);
        $this->bindRegistry(new FakeTask('demo'));

        $run = $this->claim('demo', 7, ['task_key' => 'demo', 'bot_user_id' => 7, 'config' => []]);
        $run->status = TaskRun::STATUS_PENDING;
        $run->attempts = BotDrainJob::MAX_ATTEMPTS;
        $run->error = '上次失败原因';
        $run->save();

        (new BotDrainJob())->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_FAILED, $run->status);
        self::assertSame('上次失败原因', $run->error);
        self::assertEmpty(FakeTask::$executed, '重试次数已用尽时不应再次执行');
    }

    public function test_running_row_is_not_claimed_by_another_drain(): void
    {
        $this->makeBot(7, true, ['demo' => []]);
        $this->bindRegistry(new FakeTask('demo'));

        $run = $this->claim('demo', 7, ['task_key' => 'demo', 'bot_user_id' => 7, 'config' => []]);
        $run->status = TaskRun::STATUS_RUNNING;
        $run->attempts = 1;
        $run->save();

        (new BotDrainJob())->handle($this->container);

        $run = TaskRun::find($run->id);
        self::assertSame(TaskRun::STATUS_RUNNING, $run->status);
        self::assertSame(1, $run->attempts);
        self::assertEmpty(FakeTask::$executed, '已被其他 worker 领取的运行不能被重复执行');
    }

    private function bindRegistry(FakeTask|NoopTask $task): void
    {
        $this->container->instance(
            TaskTypeRegistry::class,
            new TaskTypeRegistry([$task::class], fn (): object => $task),
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function claim(string $taskKey, int $userId, array $context): TaskRun
    {
        $run = $this->runs->claim($taskKey, $userId, $taskKey.'|'.$userId.'|'.md5(json_encode($context) ?: ''), null, $context);
        self::assertNotNull($run);

        return $run;
    }

    /**
     * 假并发池：记录调用（条目数 / 并发值 / 权重顺序），并在测试进程内
     * 逐条调用真实 TaskExecutor 模拟子进程的执行效果。
     */
    private function fakeRunner(): object
    {
        return new class extends TaskPoolRunner {
            /** @var array<int, array{count: int, concurrency: int, bot_user_ids: array<int, int>}> */
            public array $calls = [];

            public ?TaskExecutor $executor = null;

            public function __construct()
            {
            }

            public function run(array $items, int $concurrency, int $defaultAttempt = 1): int
            {
                $this->calls[] = [
                    'count' => count($items),
                    'concurrency' => $concurrency,
                    'bot_user_ids' => array_column($items, 'bot_user_id'),
                ];

                $failures = 0;

                foreach ($items as $item) {
                    if ($this->executor?->run($item, (int) ($item['attempt'] ?? $defaultAttempt)) !== null) {
                        $failures++;
                    }
                }

                return $failures;
            }
        };
    }
}

final class DrainDenyPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceDeny();
    }
}

final class DrainAllowPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceAllow();
    }
}
