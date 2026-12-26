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

namespace Lcoy\BotPlatform\Event\Listener;

use Flarum\Discussion\Event\Started;
use Lcoy\BotPlatform\Event\EventPlanner;

/**
 * 核心事件监听器：有新讨论开启时交给 EventPlanner 做轻量匹配入队。
 */
class DiscussionStarted
{
    public function __construct(
        private readonly EventPlanner $planner,
    ) {
    }

    public function handle(Started $event): void
    {
        $this->planner->dispatch($event);
    }
}
