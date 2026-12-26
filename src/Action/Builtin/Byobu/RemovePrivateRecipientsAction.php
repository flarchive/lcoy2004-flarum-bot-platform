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

namespace Lcoy\BotPlatform\Action\Builtin\Byobu;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\Builtin\BuiltinAction;
use Lcoy\BotPlatform\Contracts\ActionContext;

final class RemovePrivateRecipientsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'byobu:recipients.remove';
    }

    public function describe(): array
    {
        return [
            'label' => '移除私密讨论收件人',
            'description' => '从私密讨论移除收件用户或用户组（依赖 fof/byobu）。',
            'group' => 'byobu',
            'input' => [
                'discussionId' => ['type' => 'integer', 'required' => true],
                'userIds' => ['type' => 'array', 'default' => []],
                'groupIds' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->removePrivateRecipients(
            $actor,
            (int) $input['discussionId'],
            (array) $input['userIds'],
            (array) $input['groupIds'],
        );
    }
}
