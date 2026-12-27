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

use Flarum\User\User;
use Lcoy\BotPlatform\Action\Builtin\BuiltinAction;
use Lcoy\BotPlatform\Contracts\ActionContext;

final class SendDialogMessageAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:dialog.send';
    }

    public function describe(): array
    {
        return [
            'label' => '发送会话消息',
            'description' => '向已有私信会话发送一条消息（依赖 flarum/messages）。',
            'group' => 'messages',
            'input' => [
                'dialogId' => ['type' => 'integer', 'required' => true],
                'content' => ['type' => 'text', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->sendDialogMessage($actor, (int) $input['dialogId'], (string) $input['content']);
    }
}
