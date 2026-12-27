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

final class MakeDiscussionPublicAction extends BuiltinAction
{
    public function name(): string
    {
        return 'byobu:discussion.makePublic';
    }

    public function describe(): array
    {
        return [
            'label' => '私密讨论转为公开',
            'description' => '把私密讨论转为公开讨论（依赖 fof/byobu）。',
            'group' => 'byobu',
            'input' => [
                'discussionId' => ['type' => 'integer', 'required' => true],
                'tagIds' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->makeDiscussionPublic(
            $actor,
            (int) $input['discussionId'],
            (array) $input['tagIds'],
        );
    }
}
