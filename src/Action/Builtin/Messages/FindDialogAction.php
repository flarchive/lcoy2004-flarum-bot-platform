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

final class FindDialogAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:dialog.find';
    }

    public function describe(): array
    {
        return [
            'label' => '查询单个会话',
            'description' => '取单个私信会话资源，不存在或非成员返回 null（依赖 flarum/messages）。',
            'group' => 'messages',
            'input' => [
                'dialogId' => ['type' => 'integer', 'required' => true],
                'include' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->findDialog($actor, (int) $input['dialogId'], (array) $input['include']);
    }
}
