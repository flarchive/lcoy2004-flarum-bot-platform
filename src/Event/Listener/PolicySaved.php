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

use FoF\Terms\Policy;
use Lcoy\BotPlatform\Bot\BotPolicyAcceptance;

/**
 * FoF Terms 条款新增或更新后，自动为全部机器人补接受记录。
 *
 * FoF Terms 的 update()/store() 没有派发自定义事件，只有 Eloquent 的
 * Policy saved 事件可监听；监听器只负责触发，具体逻辑集中在
 * BotPolicyAcceptance（含清条款缓存与条款指纹更新）。
 */
class PolicySaved
{
    public function __construct(
        private readonly BotPolicyAcceptance $terms,
    ) {
    }

    public function handle(Policy $policy): void
    {
        $this->terms->handlePolicyChanged();
    }
}
