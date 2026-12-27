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

final class MarkDialogReadAction extends BuiltinAction
{
    public function name(): string
    {
        return 'messages:dialog.markRead';
    }

    public function describe(): array
    {
        return [
            'label' => '标记会话已读',
            'description' => '把私信会话标记为已读（幂等，依赖 flarum/messages）。',
            'group' => 'messages',
            'input' => [
                'dialogId' => ['type' => 'integer', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->markDialogRead($actor, (int) $input['dialogId']);
    }
}
