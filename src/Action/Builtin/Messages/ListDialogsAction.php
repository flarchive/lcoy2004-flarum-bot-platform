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

final class ListDialogsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:dialog.list';
    }

    public function describe(): array
    {
        return [
            'label' => '列出私信会话',
            'description' => '列出机器人作为成员的会话，可带 JSON:API 查询参数（依赖 flarum/messages）。',
            'group' => 'messages',
            'input' => [
                'queryParams' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->listDialogs($actor, (array) $input['queryParams']);
    }
}
