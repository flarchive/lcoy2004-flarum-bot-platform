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

namespace Lcoy\BotPlatform\Action\Builtin\Messages;

use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Contracts\BotActionProvider;

/**
 * 内置适配：flarum/messages（优先级 0 基线，可被第三方更高优先级覆盖）。
 */
final class MessagesActions implements BotActionProvider
{
    public function __construct(private readonly BotAction $actions)
    {
    }

    public function handlers(): array
    {
        return [
            new SendDirectMessageAction($this->actions),
            new StartDialogAction($this->actions),
            new SendDialogMessageAction($this->actions),
            new ListDialogsAction($this->actions),
            new FindDialogAction($this->actions),
            new DialogMessagesAction($this->actions),
            new MarkDialogReadAction($this->actions),
        ];
    }
}
