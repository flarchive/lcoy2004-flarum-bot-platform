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

final class DialogMessagesAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:dialog.messages';
    }

    public function describe(): array
    {
        return [
            'label' => '列出会话消息',
            'description' => '读取指定私信会话的消息（默认最新在前，依赖 flarum/messages）。',
            'group' => 'messages',
            'input' => [
                'dialogId' => ['type' => 'integer', 'required' => true],
                'queryParams' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->dialogMessages($actor, (int) $input['dialogId'], (array) $input['queryParams']);
    }
}
