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

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use Lcoy\BotPlatform\Run\RunManager;

/**
 * 运行记录维护：按保留天数修剪终态记录（每日 03:30 由调度器触发，
 * 也可手动执行）。清扫卡死记录是 tick 的职责，与这里解耦。
 */
class PruneCommand extends AbstractCommand
{
    public function __construct(
        private readonly RunManager $runs,
        private readonly SettingsRepositoryInterface $settings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('bot-platform:prune')
            ->setDescription('修剪过期的机器人任务运行记录');
    }

    protected function fire(): int
    {
        $days = max(1, (int) $this->settings->get('lcoy-bot-platform.runs.retention_days', 30));

        $deleted = $this->runs->pruneFinished($days, Carbon::now());

        $this->info(sprintf('已删除 %d 条超过 %d 天的终态运行记录。', $deleted, $days));

        return 0;
    }
}
