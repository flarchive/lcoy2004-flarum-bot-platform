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

final class DiscussionRecipientsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'byobu:discussion.recipients';
    }

    public function describe(): array
    {
        return [
            'label' => '读取私密讨论收件人',
            'description' => '读取私密讨论当前收件用户与用户组 ID 列表（依赖 fof/byobu）。',
            'group' => 'byobu',
            'input' => [
                'discussionId' => ['type' => 'integer', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->discussionRecipients($actor, (int) $input['discussionId']);
    }
}
