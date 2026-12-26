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

namespace Lcoy\BotPlatform\Action\Builtin;

use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Contracts\BotActionHandler;

/**
 * 平台内置动作的公共基类：统一注入 BotAction，具体动作由子类声明。
 */
abstract class BuiltinAction implements BotActionHandler
{
    public function __construct(protected readonly BotAction $actions)
    {
    }
}
