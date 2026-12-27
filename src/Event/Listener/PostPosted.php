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

use Flarum\Post\Event\Posted;
use Lcoy\BotPlatform\Event\EventPlanner;

/**
 * 核心事件监听器：有帖子发布时交给 EventPlanner 做轻量匹配入队。
 *
 * 注意 Flarum 2.x 的事件命名：1.x 的 PostWasPosted 在 2.x 中是
 * Flarum\Post\Event\Posted（同理 DiscussionWasStarted → Started）。
 */
class PostPosted
{
    public function __construct(
        private readonly EventPlanner $planner,
    ) {
    }

    public function handle(Posted $event): void
    {
        $this->planner->dispatch($event);
    }
}
