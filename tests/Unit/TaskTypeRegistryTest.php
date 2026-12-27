<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Illuminate\Container\Container;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use PHPUnit\Framework\TestCase;

/**
 * 验收 1 —— 任务类型注册表：外部扩展注册任务后，调度/事件路径都能
 * 从注册表发现它；核心不依赖任何具体实现。
 */
final class TaskTypeRegistryTest extends TestCase
{
    public function test_external_extensions_are_discovered_via_container_extend(): void
    {
        $container = new Container();

        // 服务提供者注册的基线绑定（BotPlatformServiceProvider 的行为）。
        $container->singleton('lcoy.bot-platform.task-classes', fn (): array => []);

        // 外部扩展经 Extend\BotTaskTypes 注册（对同一个数组绑定 extend）。
        $container->extend('lcoy.bot-platform.task-classes', static function (array $existing): array {
            return array_merge($existing, [FakeTask::class]);
        });

        $registry = new TaskTypeRegistry(
            $container->make('lcoy.bot-platform.task-classes'),
            static fn (string $class) => $container->make($class),
        );

        self::assertFalse($registry->isEmpty());
        self::assertTrue($registry->has('fake'));
        self::assertSame('fake', $registry->get('fake')->getKey());
    }

    public function test_extend_before_provider_binding_still_works(): void
    {
        // 反向顺序：先 extend、后注册基线绑定（对应 bot-platform 在
        // 其他扩展之后才启用/加载的场景）。Laravel 的延迟扩展机制
        // 必须把追加的类名保留下来。
        $container = new Container();
        $container->extend('lcoy.bot-platform.task-classes', static function (array $existing): array {
            return array_merge($existing, [FakeTask::class]);
        });
        $container->singleton('lcoy.bot-platform.task-classes', fn (): array => []);

        $classes = $container->make('lcoy.bot-platform.task-classes');

        self::assertContains(FakeTask::class, $classes);
    }

    public function test_duplicate_keys_fail_fast_at_boot(): void
    {
        $registry = new TaskTypeRegistry(
            [FakeTask::class, DuplicateTask::class],
            static fn (string $class) => new $class(),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('任务类型 key 冲突');

        $registry->all();
    }

    public function test_invalid_key_is_skipped(): void
    {
        $registry = new TaskTypeRegistry(
            [OverlongKeyTask::class, EmptyKeyTask::class, CronTask::class],
            static fn (string $class) => new $class(),
        );

        // 超出 task_key varchar(100) 或空 key 的类型直接跳过。
        self::assertSame(['cron-task'], array_keys($registry->all()));
    }

    public function test_broken_constructor_is_isolated_and_not_retried(): void
    {
        $calls = 0;

        $registry = new TaskTypeRegistry(
            [ExplodingFactoryTask::class, CronTask::class],
            static function (string $class) use (&$calls): FakeTask {
                $calls++;

                if ($class === ExplodingFactoryTask::class) {
                    throw new \RuntimeException('依赖解析失败');
                }

                return new $class();
            },
        );

        // 一个任务类型构造失败不能拖垮其他任务；全部失败时也不重复重试。
        self::assertSame(['cron-task'], array_keys($registry->all()));
        self::assertSame(['cron-task'], array_keys($registry->all()));
        self::assertSame(2, $calls);
    }

    public function test_broken_schedule_or_event_declaration_is_isolated(): void
    {
        $registry = new TaskTypeRegistry(
            [CronTask::class, BrokenScheduleTask::class, BrokenEventsTask::class, EventOnlyTask::class],
            static fn (string $class) => new $class(),
        );

        // 单个扩展的 getSchedule()/getEvents() 抛错只跳过它自己，不让整分钟心跳崩掉。
        self::assertSame(['cron-task'], array_keys($registry->scheduled()));
        self::assertSame(['event-task'], array_keys($registry->forEvent(\Flarum\Post\Event\Posted::class)));
    }

    public function test_scheduled_and_event_views(): void
    {
        $registry = new TaskTypeRegistry(
            [CronTask::class, EventOnlyTask::class],
            static fn (string $class) => new $class(),
        );

        self::assertSame(['cron-task'], array_keys($registry->scheduled()));
        self::assertSame(['event-task'], array_keys($registry->forEvent(\Flarum\Post\Event\Posted::class)));
        self::assertSame([], array_keys($registry->forEvent(\Flarum\Discussion\Event\Started::class)));
    }

    public function test_scheduled_and_event_views_are_cached(): void
    {
        $registry = new TaskTypeRegistry(
            [CountingEventTask::class],
            static fn (string $class) => new $class(),
        );

        $type = $registry->get('counting-event');
        self::assertInstanceOf(CountingEventTask::class, $type);

        $registry->scheduled();
        $registry->scheduled();
        $registry->forEvent(\Flarum\Post\Event\Posted::class);
        $registry->forEvent(\Flarum\Post\Event\Posted::class);

        self::assertSame(1, $type->scheduleCalls);
        self::assertSame(1, $type->eventCalls, '事件映射只需扫描一次，后续事件 O(1) 命中');
    }

    public function test_descriptors_expose_common_metadata(): void
    {
        $registry = new TaskTypeRegistry(
            [CronTask::class, EventOnlyTask::class],
            static fn (string $class) => new $class(),
        );

        $descriptors = $registry->descriptors();

        self::assertCount(2, $descriptors);
        self::assertSame([
            'key' => 'cron-task',
            'label' => 'Fake Task fake',
            'requiredCapabilities' => [],
            'schedule' => '*/10 * * * *',
            'events' => [],
            'configSchema' => [],
            'provider' => CronTask::class,
        ], $descriptors[0]);
        self::assertSame('event-task', $descriptors[1]['key']);
        self::assertSame([\Flarum\Post\Event\Posted::class], $descriptors[1]['events']);
    }

    public function test_descriptors_are_cached_after_first_build(): void
    {
        $type = new CountingDescriptorTask();
        $registry = new TaskTypeRegistry(
            [CountingDescriptorTask::class],
            static fn (string $class) => $type,
        );

        $first = $registry->descriptors();
        $second = $registry->descriptors();

        self::assertSame($first, $second);
        self::assertSame(1, $type->labelCalls, '任务元数据应只组装一次');
    }
}

final class DuplicateTask extends FakeTask
{
    public function getKey(): string
    {
        return 'fake'; // 与 FakeTask 冲突
    }
}

final class CronTask extends FakeTask
{
    public function getKey(): string
    {
        return 'cron-task';
    }

    public function getSchedule(): ?string
    {
        return '*/10 * * * *';
    }
}

final class EventOnlyTask extends FakeTask
{
    public function getKey(): string
    {
        return 'event-task';
    }

    public function getEvents(): array
    {
        return [\Flarum\Post\Event\Posted::class];
    }
}

final class CountingDescriptorTask extends FakeTask
{
    public int $labelCalls = 0;

    public function getKey(): string
    {
        return 'counting-descriptor';
    }

    public function getLabel(): string
    {
        $this->labelCalls++;

        return parent::getLabel();
    }
}

final class OverlongKeyTask extends FakeTask
{
    public function getKey(): string
    {
        return str_repeat('k', TaskTypeRegistry::MAX_KEY_LENGTH + 1);
    }
}

final class EmptyKeyTask extends FakeTask
{
    public function getKey(): string
    {
        return '';
    }
}

final class ExplodingFactoryTask extends FakeTask
{
    public function getKey(): string
    {
        return 'exploding';
    }
}

final class BrokenScheduleTask extends FakeTask
{
    public function getKey(): string
    {
        return 'broken-schedule';
    }

    public function getSchedule(): ?string
    {
        throw new \RuntimeException('坏掉的 getSchedule');
    }
}

final class CountingEventTask extends FakeTask
{
    public int $scheduleCalls = 0;
    public int $eventCalls = 0;

    public function getKey(): string
    {
        return 'counting-event';
    }

    public function getSchedule(): ?string
    {
        $this->scheduleCalls++;

        return '*/5 * * * *';
    }

    public function getEvents(): array
    {
        $this->eventCalls++;

        return [\Flarum\Post\Event\Posted::class];
    }
}

final class BrokenEventsTask extends FakeTask
{
    public function getKey(): string
    {
        return 'broken-events';
    }

    public function getEvents(): array
    {
        throw new \RuntimeException('坏掉的 getEvents');
    }
}
