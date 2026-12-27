<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\Access\Gate;
use Flarum\User\User;
use Illuminate\Container\Container;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionFailed;
use Lcoy\BotPlatform\Action\BotActionRegistry;
use Lcoy\BotPlatform\Capability\CapabilityDenied;
use Lcoy\BotPlatform\Contracts\ActionContext;
use Lcoy\BotPlatform\Contracts\BotActionHandler;
use Lcoy\BotPlatform\Extend\BotActions;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * 扩展动作注册表：发现、优先级协调、输入校验、权限与异常归一。
 */
final class BotActionRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        User::setGate(new Gate(new Container(), [
            AbstractPolicy::GLOBAL => [ActionAllowPolicy::class],
        ]));
    }

    protected function tearDown(): void
    {
        User::setGate(new Gate(new Container(), [
            AbstractPolicy::GLOBAL => [ActionAllowPolicy::class],
        ]));
    }

    public function test_extensions_are_discovered_via_container_extend(): void
    {
        $container = new Container();
        $container->singleton('lcoy.bot-platform.action-handlers', fn (): array => []);
        (new BotActions())->add(EchoAction::class)->extend($container);

        $registry = new BotActionRegistry(
            $container->make('lcoy.bot-platform.action-handlers'),
            static fn (string $class) => new $class(),
        );

        $descriptors = $registry->descriptors();

        self::assertCount(1, $descriptors);
        self::assertSame('blog:post.echo', $descriptors[0]['name']);
        self::assertSame('回显文章', $descriptors[0]['label']);
        self::assertSame('blog', $descriptors[0]['group']);
        self::assertSame(['blog.create'], $descriptors[0]['capabilities']);
        self::assertSame(EchoAction::class, $descriptors[0]['provider']);
        self::assertArrayHasKey('title', $descriptors[0]['input']);
    }

    public function test_call_validates_input_applies_defaults_and_passes_context(): void
    {
        $registry = $this->registry([EchoAction::class]);
        $actor = $this->actor();

        $result = $registry->call($actor, 'blog:post.echo', [
            'title' => 'Hello',
            'views' => '12',
        ], new ActionContext(9, 'blog-task', 42, 'event'));

        self::assertSame('Hello', $result['input']['title']);
        self::assertSame('draft', $result['input']['status']);
        self::assertSame(12, $result['input']['views']);
        self::assertFalse($result['input']['pinned']);
        self::assertSame(9, $result['context']['botUserId']);
        self::assertSame('blog-task', $result['context']['taskKey']);
        self::assertSame(42, $result['context']['runId']);
        self::assertSame('event', $result['context']['trigger']);
    }

    public function test_call_uses_actor_based_context_when_omitted(): void
    {
        $registry = $this->registry([EchoAction::class]);
        $actor = $this->actor();

        $result = $registry->call($actor, 'blog:post.echo', ['title' => 'Hi']);

        self::assertSame(7, $result['context']['botUserId']);
        self::assertNull($result['context']['taskKey']);
        self::assertNull($result['context']['runId']);

        $fromTask = ActionContext::fromTaskContext($actor, [
            'bot_user_id' => '7',
            'task_key' => 'blog-task',
            'run_id' => 42,
            'trigger' => 'event',
        ]);

        self::assertSame([
            'botUserId' => 7,
            'taskKey' => 'blog-task',
            'runId' => 42,
            'trigger' => 'event',
        ], $fromTask->toArray());
    }

    public function test_input_validation_aggregates_readable_errors(): void
    {
        $registry = $this->registry([EchoAction::class]);

        try {
            $registry->call($this->actor(), 'blog:post.echo', [
                'views' => 99,
                'status' => 'archived',
                'title' => 123,
            ]);

            self::fail('输入校验失败时必须抛出 BotActionFailed');
        } catch (BotActionFailed $e) {
            self::assertStringContainsString('blog:post.echo', $e->getMessage());
            self::assertStringContainsString('title', $e->getMessage());
            self::assertStringContainsString('views', $e->getMessage());
            self::assertStringContainsString('status', $e->getMessage());
        }
    }

    public function test_missing_required_field_is_rejected(): void
    {
        $registry = $this->registry([EchoAction::class]);

        $this->expectException(BotActionFailed::class);
        $this->expectExceptionMessage('缺少必填参数 title');

        $registry->call($this->actor(), 'blog:post.echo', []);
    }

    public function test_unknown_action_fails_with_readable_message(): void
    {
        $registry = $this->registry([EchoAction::class]);

        $this->expectException(BotActionFailed::class);
        $this->expectExceptionMessage('未知机器人动作：blog:post.missing');

        $registry->call($this->actor(), 'blog:post.missing');
    }

    public function test_capability_is_prechecked_through_real_gate(): void
    {
        User::setGate(new Gate(new Container(), [
            AbstractPolicy::GLOBAL => [ActionDenyPolicy::class],
        ]));

        $registry = $this->registry([EchoAction::class]);

        $this->expectException(CapabilityDenied::class);
        $this->expectExceptionMessage('blog.create');

        $registry->call($this->actor(), 'blog:post.echo', ['title' => 'Hi']);
    }

    public function test_handler_exception_is_wrapped_with_action_name(): void
    {
        $registry = $this->registry([ExplodingAction::class]);

        try {
            $registry->call($this->actor(), 'blog:post.explode', []);
            self::fail('异常应包装为 BotActionFailed');
        } catch (BotActionFailed $e) {
            self::assertStringContainsString('blog:post.explode', $e->getMessage());
            self::assertStringContainsString('boom', $e->getMessage());
            self::assertNotNull($e->getPrevious());
        }
    }

    public function test_bot_action_failed_is_passed_through_unchanged(): void
    {
        $registry = $this->registry([FailingAction::class]);

        try {
            $registry->call($this->actor(), 'blog:post.fail', []);
            self::fail('BotActionFailed 应原样透传');
        } catch (BotActionFailed $e) {
            self::assertSame('原始失败原因', $e->getMessage());
        }
    }

    public function test_duplicate_names_at_same_priority_fail_fast(): void
    {
        $registry = $this->registry([[EchoAction::class, 100], [EchoAliasAction::class, 100]]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('动作名冲突');

        $registry->all();
    }

    public function test_higher_priority_overrides_builtin_and_logs_warning(): void
    {
        $log = new CollectingLogger();

        // 内置对第三方扩展的适配（如 tags:/byobu:）属于普通命名空间，
        // 第三方/上游扩展可用更高优先级覆盖（记 warning）；core: 等平台前缀不可覆盖。
        $registry = new BotActionRegistry(
            [
                ['class' => BuiltinEchoAction::class, 'priority' => 0, 'allowReserved' => true],
                ['class' => EchoAction::class, 'priority' => 100, 'allowReserved' => false],
            ],
            static fn (string $class) => new $class(),
            $log,
        );

        $handler = $registry->get('blog:post.echo');

        self::assertSame(EchoAction::class, $handler::class);
        self::assertNotEmpty($log->warnings);
        self::assertStringContainsString('覆盖', $log->warnings[0]);
    }

    public function test_external_provider_cannot_claim_reserved_prefix(): void
    {
        $log = new CollectingLogger();

        $registry = new BotActionRegistry(
            [
                ['class' => BuiltinReplyAction::class, 'priority' => 100, 'allowReserved' => false],
                ['class' => EchoAction::class, 'priority' => 100, 'allowReserved' => false],
            ],
            static fn (string $class) => new $class(),
            $log,
        );

        self::assertNull($registry->get('core:reply'));
        self::assertNotNull($registry->get('blog:post.echo'));
        self::assertStringContainsString('保留前缀', $log->warnings[0]);
    }

    public function test_invalid_providers_are_isolated_and_skipped(): void
    {
        $log = new CollectingLogger();

        $registry = new BotActionRegistry(
            [
                BrokenConstructorAction::class,
                EmptyNameAction::class,
                OverlongNameAction::class,
                BrokenDescribeAction::class,
                EchoAction::class,
            ],
            static fn (string $class) => new $class(),
            $log,
        );

        self::assertSame(['blog:broken.describe', 'blog:post.echo'], array_keys($registry->all()));
        // BrokenDescribeAction 已注册但 describe() 失败，目录会跳过它。
        self::assertCount(1, $registry->descriptors());
        self::assertNotEmpty($log->warnings);
    }

    public function test_extender_rejects_classes_not_implementing_contract(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('必须实现');

        (new BotActions())->add(\stdClass::class);
    }

    public function test_bot_action_delegates_to_registry(): void
    {
        $registry = $this->registry([EchoAction::class]);
        $client = (new \ReflectionClass(\Flarum\Api\Client::class))->newInstanceWithoutConstructor();

        $botAction = new BotAction($client, $registry);
        $result = $botAction->action($this->actor(), 'blog:post.echo', ['title' => 'Via BotAction']);

        self::assertSame('Via BotAction', $result['input']['title']);
        self::assertSame(7, $result['context']['botUserId']);
    }

    public function test_describe_is_cached_for_descriptors_and_calls(): void
    {
        $handler = new CountingDescribeAction();
        $registry = new BotActionRegistry(
            [['class' => CountingDescribeAction::class, 'priority' => 100]],
            static fn (string $class) => $handler,
        );

        $registry->descriptors();
        $registry->call($this->actor(), 'blog:post.count', ['title' => 'a']);
        $registry->call($this->actor(), 'blog:post.count', ['title' => 'b']);

        self::assertSame(1, $handler->describeCalls, 'describe() 成功结果应在注册表内复用');
    }

    /**
     * @param array<int, array{0: class-string<BotActionHandler>, 1?: int}> $classes
     */
    private function registry(array $classes): BotActionRegistry
    {
        $entries = [];

        foreach ($classes as $item) {
            if (is_array($item)) {
                $entries[] = ['class' => $item[0], 'priority' => $item[1] ?? 100];
            } else {
                $entries[] = ['class' => $item, 'priority' => 100];
            }
        }

        return new BotActionRegistry(
            $entries,
            static fn (string $class) => new $class(),
        );
    }

    private function actor(): User
    {
        $actor = new User();
        $actor->id = 7;
        $actor->username = 'bot7';

        return $actor;
    }
}

class EchoAction implements BotActionHandler
{
    public function name(): string
    {
        return 'blog:post.echo';
    }

    public function describe(): array
    {
        return [
            'label' => '回显文章',
            'description' => '测试用动作',
            'group' => 'blog',
            'capabilities' => ['blog.create'],
            'input' => [
                'title' => ['type' => 'string', 'required' => true],
                'status' => ['type' => 'select', 'enum' => ['draft', 'published'], 'default' => 'draft'],
                'views' => ['type' => 'integer', 'min' => 0, 'max' => 20],
                'pinned' => ['type' => 'boolean', 'default' => false],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return ['input' => $input, 'context' => $context->toArray()];
    }
}

final class EchoAliasAction extends EchoAction
{
}

final class CountingDescribeAction implements BotActionHandler
{
    public int $describeCalls = 0;

    public function name(): string
    {
        return 'blog:post.count';
    }

    public function describe(): array
    {
        $this->describeCalls++;

        return [
            'label' => '计数动作',
            'input' => ['title' => ['type' => 'string', 'required' => true]],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $input;
    }
}

class BuiltinEchoAction extends EchoAction
{
    public function describe(): array
    {
        return ['label' => '内置回显', 'group' => 'blog'];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return 'builtin';
    }
}

final class BuiltinReplyAction implements BotActionHandler
{
    public function name(): string
    {
        return 'core:reply';
    }

    public function describe(): array
    {
        return ['label' => '内置回复'];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return 'builtin';
    }
}

final class ExplodingAction implements BotActionHandler
{
    public function name(): string
    {
        return 'blog:post.explode';
    }

    public function describe(): array
    {
        return ['label' => '异常动作'];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        throw new \RuntimeException('boom');
    }
}

final class FailingAction implements BotActionHandler
{
    public function name(): string
    {
        return 'blog:post.fail';
    }

    public function describe(): array
    {
        return ['label' => '失败动作'];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        throw new BotActionFailed('原始失败原因');
    }
}

final class BrokenConstructorAction implements BotActionHandler
{
    public function __construct()
    {
        throw new \RuntimeException('构造失败');
    }

    public function name(): string
    {
        return 'blog:broken.ctor';
    }

    public function describe(): array
    {
        return [];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return null;
    }
}

final class EmptyNameAction implements BotActionHandler
{
    public function name(): string
    {
        return '  ';
    }

    public function describe(): array
    {
        return [];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return null;
    }
}

final class OverlongNameAction implements BotActionHandler
{
    public function name(): string
    {
        return 'blog:'.str_repeat('x', BotActionRegistry::MAX_NAME_LENGTH);
    }

    public function describe(): array
    {
        return [];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return null;
    }
}

final class BrokenDescribeAction implements BotActionHandler
{
    public function name(): string
    {
        return 'blog:broken.describe';
    }

    public function describe(): array
    {
        throw new \RuntimeException('describe 失败');
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return null;
    }
}

final class ActionAllowPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceAllow();
    }
}

final class ActionDenyPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceDeny();
    }
}

final class CollectingLogger extends AbstractLogger
{
    /** @var array<int, string> */
    public array $warnings = [];

    public function log($level, $message, array $context = []): void
    {
        if ($level === 'warning') {
            $this->warnings[] = (string) $message;
        }
    }
}
