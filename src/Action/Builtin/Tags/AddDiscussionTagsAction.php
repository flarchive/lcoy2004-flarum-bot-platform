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

namespace Lcoy\BotPlatform\Action\Builtin\Tags;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\Builtin\BuiltinAction;
use Lcoy\BotPlatform\Contracts\ActionContext;

final class AddDiscussionTagsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:discussion.add';
    }

    public function describe(): array
    {
        return [
            'label' => '追加讨论标签',
            'description' => '保留现有标签并追加指定标签（依赖 flarum/tags）。',
            'group' => 'tags',
            'input' => [
                'discussionId' => ['type' => 'integer', 'required' => true],
                'tagIds' => ['type' => 'array', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->addTags($actor, (int) $input['discussionId'], (array) $input['tagIds']);
    }
}
