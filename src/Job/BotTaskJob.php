<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/bot-platform.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\BotPlatform\Job;

use Flarum\Queue\AbstractJob;
use Illuminate\Contracts\Container\Container;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TaskExecutor;
use Lcoy\BotPlatform\Run\TaskRun;

/**
 * 单个机器人任务的队列 Job（也是任务类型 createJob() 的默认返回）。
 *
 * 序列化面（安全关键）：只含标量与标量数组——任务 key、机器人用户
 * ID、运行记录 ID、上下文数组。绝不序列化 User/Post 等模型；所有
 * 模型在 handle() 里重新解析（队列 worker 是长驻进程，旧模型对象
 * 本身就是陈旧数据）。
 *
 * 历史兼容：当前触发链路已统一改走 BotDrainJob（从运行记录领取并
 * 由 TaskPoolRunner 并发执行），本类仅保留给旧 createJob() 调用方。
 */
class BotTaskJob extends AbstractJob
{
    use RefreshesWorkerCaches;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(
        public string $taskKey,
        public int $botUserId,
        public int $runId,
        public array $context,
    ) {
        parent::__construct();
    }

    public function handle(Container $container): void
    {
        // 队列 worker 是长驻进程：设置快照缓存必须丢弃，管理员刚保存的
        // 配置（tick 开关、频率、任务配置）才能被本次执行读到。
        $this->forgetStaleCaches($container);

        $failure = $container->make(TaskExecutor::class)->run([
            'task_key' => $this->taskKey,
            'bot_user_id' => $this->botUserId,
            'run_id' => $this->runId,
            'context' => $this->context,
        ], (int) $this->attempts());

        if ($failure !== null) {
            // 可重试失败：抛回队列按 $tries 重试；重试耗尽由 failed() 落终态。
            throw $failure;
        }
    }

    /**
     * 队列终局失败钩子（重试耗尽或同步驱动下直接失败）。
     * worker 反序列化后直接调用本方法，不注入容器，因此这里用
     * Flarum 的服务定位器 resolve()（核心 AbstractCommand 同款做法）。
     */
    public function failed(?\Throwable $e = null): void
    {
        $run = TaskRun::find($this->runId);

        if ($run === null || $run->isFinal()) {
            return;
        }

        // 优先保留执行器写入的具体失败原因。
        $reason = is_string($run->error) && $run->error !== ''
            ? (string) $run->error
            : TaskExecutor::renderError($e);

        resolve(RunManager::class)->markFailed($run, $reason);
    }
}
