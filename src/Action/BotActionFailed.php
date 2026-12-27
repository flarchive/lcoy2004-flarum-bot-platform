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

namespace Lcoy\BotPlatform\Action;

/**
 * 以机器人身份执行论坛动作失败的统一异常。
 *
 * 消息面向管理员，可直接写进运行记录（bot_task_runs.error）。
 */
class BotActionFailed extends \RuntimeException
{
}
