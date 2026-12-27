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

namespace Lcoy\BotPlatform\Console;

use Flarum\Console\AbstractCommand;
use Lcoy\BotPlatform\Run\TaskExecutor;

/**
 * 内部隐藏命令：由 TaskPoolRunner 以独立子进程并发执行单个机器人任务。
 * 不属于用户日常使用的命令（不出现在 php flarum list 中）。
 */
class RunTaskCommand extends AbstractCommand
{
    public const NAME = 'bot-platform:run-task';

    /** 可重试失败的退出码约定（0 成功/终态，2 负载无效）。 */
    public const EXIT_RETRYABLE = 75;

    public function __construct(
        private readonly TaskExecutor $executor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName(self::NAME);
        $this->setDescription('内部命令：以子进程执行单个机器人任务');
        $this->setHidden(true);
    }

    protected function fire(): int
    {
        $raw = defined('STDIN') ? stream_get_contents(STDIN) : '';
        $item = json_decode(trim((string) $raw), true);

        if (! is_array($item) || ! isset($item['run_id'], $item['task_key'], $item['bot_user_id'])) {
            $this->error('无效的任务负载。');

            return 2;
        }

        $failure = $this->executor->run($item, max(1, (int) ($item['attempt'] ?? 1)));

        return $failure === null ? 0 : self::EXIT_RETRYABLE;
    }
}
