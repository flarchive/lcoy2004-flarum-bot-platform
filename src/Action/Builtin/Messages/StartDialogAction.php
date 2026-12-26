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

final class StartDialogAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:dialog.start';
    }

    public function describe(): array
    {
        return [
            'label' => '发起新私信会话',
            'description' => '按收件用户/用户组发起新私信会话（依赖 flarum/messages）。',
            'group' => 'messages',
            'input' => [
                'userIds' => ['type' => 'array', 'required' => true],
                'content' => ['type' => 'text', 'required' => true],
                'groupIds' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->startDialog(
            $actor,
            (array) $input['userIds'],
            (string) $input['content'],
            (array) $input['groupIds'],
        );
    }
}
