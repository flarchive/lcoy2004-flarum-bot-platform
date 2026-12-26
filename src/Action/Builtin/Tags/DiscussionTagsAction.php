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

final class DiscussionTagsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:discussion.list';
    }

    public function describe(): array
    {
        return [
            'label' => '读取讨论标签',
            'description' => '读取讨论当前标签资源列表；讨论不可见返回 null（依赖 flarum/tags）。',
            'group' => 'tags',
            'input' => [
                'discussionId' => ['type' => 'integer', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->discussionTags($actor, (int) $input['discussionId']);
    }
}
