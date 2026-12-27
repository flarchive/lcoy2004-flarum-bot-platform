<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\Access\Gate;
use Flarum\User\User;
use Lcoy\BotPlatform\Capability\CapabilityDenied;
use Lcoy\BotPlatform\Capability\CapabilityGuard;
use Lcoy\BotPlatform\Tests\Support\FakeTask;
use PHPUnit\Framework\TestCase;

/**
 * 验收 4 —— 权限拒绝：机器人账号无权限时任务失败并记录可读错误，
 * 不绕过授权。这里走的是真实授权链路：User::can() → Gate → Policy。
 */
final class CapabilityGuardTest extends TestCase
{
    protected function setUp(): void
    {
        // 真实的 Flarum Gate，挂一条“全拒绝”全局策略：任何能力都会被
        // FORCE_DENY。比起 mock User::can，这验证了平台没有旁路。
        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [DenyEverythingPolicy::class],
        ]));
    }

    protected function tearDown(): void
    {
        // 恢复为“全允许”的 Gate，避免污染同进程的其他用例。
        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [AllowEverythingPolicy::class],
        ]));
    }

    public function test_denied_actor_throws_readable_error_without_bypassing_gate(): void
    {
        $actor = new User();
        $actor->id = 7;
        $actor->username = 'bot7';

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

        // 真实链路：能力必须经过 User::can → Gate（被策略拒绝）。
        self::assertFalse($actor->can('reply'));

        try {
            (new CapabilityGuard())->assert($actor, $task, []);

            self::fail('缺少能力时必须抛出 CapabilityDenied');
        } catch (CapabilityDenied $e) {
            // 错误信息面向管理员：指明账号、任务与缺失能力。
            self::assertStringContainsString('权限不足', $e->getMessage());
            self::assertStringContainsString('bot7', $e->getMessage());
            self::assertStringContainsString('reply', $e->getMessage());
            self::assertStringContainsString('needs-reply', $e->getMessage());
        }
    }

    public function test_allowed_actor_passes(): void
    {
        // tearDown 的“全允许”也验证放行路径；这里显式构造允许的 Gate。
        User::setGate(new Gate(new \Illuminate\Container\Container(), [
            AbstractPolicy::GLOBAL => [AllowEverythingPolicy::class],
        ]));

        $actor = new User();
        $actor->id = 7;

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

        (new CapabilityGuard())->assert($actor, $task, []);

        // 不抛异常即通过。
        self::assertTrue(true);
    }

    public function test_task_without_capabilities_never_calls_gate(): void
    {
        $actor = new User();
        $actor->id = 7;

        // 全拒绝 Gate 下，无能力要求的任务依然放行。
        (new CapabilityGuard())->assert($actor, new class extends FakeTask {
            public function getKey(): string
            {
                return 'no-capabilities';
            }
        }, []);

        self::assertTrue(true);
    }
}

final class DenyEverythingPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceDeny();
    }
}

final class AllowEverythingPolicy extends AbstractPolicy
{
    public function can(User $actor, string $ability, string|object|null $instance): string
    {
        return $this->forceAllow();
    }
}
