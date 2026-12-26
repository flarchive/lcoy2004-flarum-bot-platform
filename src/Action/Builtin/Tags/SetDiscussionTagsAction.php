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

final class SetDiscussionTagsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:discussion.set';
    }

    public function describe(): array
    {
        return [
            'label' => '全量设置讨论标签',
            'description' => '替换讨论的标签集合（依赖 flarum/tags，标签 ID 或 slug 均可）。',
            'group' => 'tags',
            'input' => [
                'discussionId' => ['type' => 'integer', 'required' => true],
                'tagIds' => ['type' => 'array', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->tagDiscussion($actor, (int) $input['discussionId'], (array) $input['tagIds']);
    }
}
