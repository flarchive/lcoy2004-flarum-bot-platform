<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Event\EventPlanner;
use Lcoy\BotPlatform\Job\BotDrainJob;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TriggerDispatcher;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Lcoy\BotPlatform\Tests\Support\ArraySettings;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use Lcoy\BotPlatform\Tests\Support\SpyQueue;
use Psr\Log\NullLogger;

/**
 * 验收 3 + 5 —— 事件触发：监听器只入队、绝不执行任务；相同 dedupe
 * 重复触发不会重复入队（唯一索引幂等）。
 */
final class EventPlannerTest extends DatabaseTestCase
{
    public function test_listener_only_enqueues_never_executes(): void
    {
        $this->makeBot(7, true, ['event-fake' => []]);

        [$planner, $queue] = $this->planner();

        $planner->dispatch($this->postedEvent(101));

        self::assertCount(1, $queue->pushed, '应恰好入队一个 Job');
        self::assertEmpty(FakeTask::$executed, '监听器绝不能执行任务');

        // 事件只排入统一 Drain Job；任务上下文与目标 info 存入运行记录。
        $job = $queue->pushed[0];
        self::assertInstanceOf(BotDrainJob::class, $job);

        $run = \Lcoy\BotPlatform\Run\TaskRun::query()->where('task_key', 'event-fake')->first();
        self::assertNotNull($run);
        self::assertSame(7, (int) $run->bot_user_id);
        self::assertSame(101, $run->context['target_id']);
        self::assertSame('event-fake', $run->context['task_key']);
        self::assertNotEmpty($run->context['dedupe_key']);
    }

    public function test_same_event_twice_is_deduplicated_by_unique_index(): void
    {
        $this->makeBot(7, true, ['event-fake' => []]);

        [$planner, $queue] = $this->planner();

        $planner->dispatch($this->postedEvent(101));
        $planner->dispatch($this->postedEvent(101));

        // 第二次触发撞 dedupe_key 唯一索引：不再占用、不再入队。
        self::assertCount(1, $queue->pushed);
        self::assertSame(1, \Lcoy\BotPlatform\Run\TaskRun::query()->where('task_key', 'event-fake')->count());
    }

    public function test_platform_envelope_overrides_spoofed_build_context(): void
    {
        $this->makeBot(7, true, ['event-spoof' => ['message' => 'real']]);

        $task = new class extends FakeTask {
            public function getKey(): string
            {
                return 'event-spoof';
            }

            public function getEvents(): array
            {
                return [\Flarum\Post\Event\Posted::class];
            }

            public function buildContext(object $event): array
            {
                return [
                    'target_id' => 101,
                    'task_key' => 'spoofed',
                    'bot_user_id' => 999,
                    'trigger' => 'spoofed',
                    'config' => ['message' => 'evil'],
                    'persona' => 'evil',
                ];
            }
        };

        $queue = new SpyQueue();
        $registry = new TaskTypeRegistry([$task::class], fn (): FakeTask => $task);

        $planner = new EventPlanner(
            $registry,
            new BotAccountService(),
            new TriggerDispatcher(new RunManager(new NullLogger()), $queue),
            new ArraySettings(['lcoy-bot-platform.events.ignore_bot_actors' => true]),
            new NullLogger(),
        );

        $planner->dispatch($this->postedEvent(101));

        $run = \Lcoy\BotPlatform\Run\TaskRun::query()->where('task_key', 'event-spoof')->first();
        self::assertNotNull($run);
        self::assertSame('event-spoof', $run->context['task_key']);
        self::assertSame(7, $run->context['bot_user_id']);
        self::assertSame('event', $run->context['trigger']);
        self::assertSame(['message' => 'real'], $run->context['config']);
        self::assertNull($run->context['persona']);
        self::assertSame(101, $run->context['target_id']);
    }

    public function test_dispatch_never_throws_when_registry_fails(): void
    {
        $registry = new TaskTypeRegistry(
            [FakeTask::class],
            static function (): object {
                throw new \RuntimeException('registry boom');
            },
        );
        $queue = new SpyQueue();

        $planner = new EventPlanner(
            $registry,
            new BotAccountService(),
            new TriggerDispatcher(new RunManager(new NullLogger()), $queue),
            new ArraySettings(),
            new NullLogger(),
        );

        // 不抛异常即可：机器人平台故障绝不能打挂用户的发帖请求。
        $planner->dispatch($this->postedEvent(101));
        self::assertSame([], $queue->pushed);
    }

    public function test_bot_not_subscribed_to_task_is_ignored(): void
    {
        $this->makeBot(7, true, ['other-task' => []]);

        [$planner, $queue] = $this->planner();

        $planner->dispatch($this->postedEvent(101));

        self::assertSame([], $queue->pushed);
    }

    public function test_unrelated_events_are_ignored_without_queries(): void
    {
        $this->makeBot(7, true, ['event-fake' => []]);

        [$planner, $queue] = $this->planner();

        // Started 事件没有任何任务订阅：注册表短路，零入队。
        $planner->dispatch(new \Flarum\Discussion\Event\Started($this->fakeDiscussion()));

        self::assertSame([], $queue->pushed);
        self::assertEmpty(FakeTask::$executed);
    }

    private function postedEvent(int $postId): Posted
    {
        $post = new CommentPost();
        $post->id = $postId;
        $post->discussion_id = 55;
        $post->user_id = 42;

        return new Posted($post, null);
    }

    private function fakeDiscussion(): \Flarum\Discussion\Discussion
    {
        // 不设置 title：其 mutator 依赖 Formatter 服务（未启动的应用里
        // resolve() 会失败）；本测试只关心事件类的匹配，不需要标题。
        $discussion = new \Flarum\Discussion\Discussion();
        $discussion->id = 55;

        return $discussion;
    }

    /**
     * @return array{0: EventPlanner, 1: SpyQueue}
     */
    private function planner(): array
    {
        $task = new class extends FakeTask {
            public function getKey(): string
            {
                return 'event-fake';
            }

            public function getEvents(): array
            {
                return [\Flarum\Post\Event\Posted::class];
            }

            public function buildContext(object $event): array
            {
                if ($event instanceof Posted) {
                    return [
                        'target_id' => (int) $event->post->id,
                        'discussion_id' => (int) $event->post->discussion_id,
                    ];
                }

                return [];
            }
        };

        $registry = new TaskTypeRegistry([$task::class], fn (): FakeTask => $task);

        $queue = new SpyQueue();
        $settings = new ArraySettings(['lcoy-bot-platform.events.ignore_bot_actors' => true]);

        $planner = new EventPlanner(
            $registry,
            new BotAccountService(),
            new TriggerDispatcher(new RunManager(new NullLogger()), $queue),
            $settings,
            new NullLogger(),
        );

        return [$planner, $queue];
    }
}
