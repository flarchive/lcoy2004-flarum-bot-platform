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

final class StartPrivateDiscussionAction extends BuiltinAction
{
    public function name(): string
    {
        return 'byobu:discussion.start';
    }

    public function describe(): array
    {
        return [
            'label' => '发起私密讨论',
            'description' => '发起仅收件人可见的私密讨论，机器人自动加入（依赖 fof/byobu）。',
            'group' => 'byobu',
            'input' => [
                'title' => ['type' => 'string', 'required' => true],
                'content' => ['type' => 'text', 'required' => true],
                'userIds' => ['type' => 'array', 'default' => []],
                'groupIds' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->startPrivateDiscussion(
            $actor,
            (string) $input['title'],
            (string) $input['content'],
            (array) $input['userIds'],
            (array) $input['groupIds'],
        );
    }
}
