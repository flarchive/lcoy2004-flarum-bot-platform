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

final class SendDirectMessageAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:direct.send';
    }

    public function describe(): array
    {
        return [
            'label' => '发送私信给用户',
            'description' => '给单个用户发私信（已有直接会话时复用），依赖 flarum/messages。',
            'group' => 'messages',
            'input' => [
                'userId' => ['type' => 'integer', 'required' => true],
                'content' => ['type' => 'text', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->sendDirectMessage($actor, (int) $input['userId'], (string) $input['content']);
    }
}
