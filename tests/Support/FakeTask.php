<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Support;

use Flarum\User\User;
use Lcoy\BotPlatform\Task\AbstractBotTaskType;

/**
 * 可配置的测试任务：静态记录 execute() 调用，用于断言
 * “监听器只入队、绝不执行”以及能力检查路径。测试夹具会继承它，
 * 因此不设 final。
 */
class FakeTask extends AbstractBotTaskType
{
    /** @var array<int, array{context: array<string, mixed>, actor: User}> */
    public static array $executed = [];

    public bool $throw = false;

    public function __construct(
        private readonly string $key = 'fake',
        private readonly ?string $schedule = null,
        private readonly array $events = [],
        private readonly array $capabilities = [],
    ) {
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return 'Fake Task '.$this->key;
    }

    public function getRequiredCapabilities(): array
    {
        return $this->capabilities;
    }

    public function getSchedule(): ?string
    {
        return $this->schedule;
    }

    public function getEvents(): array
    {
        return $this->events;
    }

    public function getConfigSchema(): array
    {
        return [];
    }

    public function execute(array $context, User $actor): void
    {
        self::$executed[] = ['context' => $context, 'actor' => $actor];

        if ($this->throw) {
            throw new \RuntimeException('FakeTask 故意失败');
        }
    }
}
