<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Support;

use Illuminate\Contracts\Queue\Queue;

/**
 * 队列间谍：记录 push 进来的所有 Job，断言“只入队、不执行”就靠它。
 * 不设 final：个别用例继承它并覆盖 push 来模拟入队失败。
 */
class SpyQueue implements Queue
{
    /** @var array<int, object> */
    public array $pushed = [];

    /** @var array<int, string|null> 与 $pushed 下标对齐：每个 Job 入队的目标队列名 */
    public array $queues = [];

    public function push($job, $data = '', $queue = null): mixed
    {
        $this->pushed[] = $job;
        $this->queues[] = $queue;

        return 'test-job-id';
    }

    public function size($queue = null): int
    {
        return count($this->pushed);
    }

    public function pushOn($queue, $job, $data = ''): mixed
    {
        return $this->push($job, $data, $queue);
    }

    public function pushRaw($payload, $queue = null, array $options = []): mixed
    {
        return null;
    }

    public function later($delay, $job, $data = '', $queue = null): mixed
    {
        return null;
    }

    public function laterOn($queue, $delay, $job, $data = ''): mixed
    {
        return null;
    }

    public function bulk($jobs, $data = '', $queue = null): mixed
    {
        foreach ($jobs as $job) {
            $this->push($job, $data, $queue);
        }

        return null;
    }

    public function pop($queue = null): ?object
    {
        return null;
    }

    public function getConnectionName(): string
    {
        return 'spy';
    }

    public function setConnectionName($name): static
    {
        return $this;
    }

    // —— Illuminate\Queue\Queue 合同新增的统计方法（带默认实现）。 ——

    public function pendingSize($queue = null): int
    {
        return 0;
    }

    public function delayedSize($queue = null): int
    {
        return 0;
    }

    public function reservedSize($queue = null): int
    {
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null): mixed
    {
        return null;
    }
}
