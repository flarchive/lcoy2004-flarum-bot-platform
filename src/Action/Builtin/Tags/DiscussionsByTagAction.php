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

final class DiscussionsByTagAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:discussion.byTag';
    }

    public function describe(): array
    {
        return [
            'label' => '按标签查讨论',
            'description' => '按标签 slug 筛选讨论，多个逗号分隔，前缀 - 排除（依赖 flarum/tags）。',
            'group' => 'tags',
            'input' => [
                'tagSlug' => ['type' => 'string', 'required' => true],
                'queryParams' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->discussionsByTag($actor, (string) $input['tagSlug'], (array) $input['queryParams']);
    }
}
