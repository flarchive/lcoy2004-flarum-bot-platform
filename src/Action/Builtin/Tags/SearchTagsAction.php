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

final class SearchTagsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:search';
    }

    public function describe(): array
    {
        return [
            'label' => '搜索标签',
            'description' => '按关键词搜索标签，limit 需在 1–50 之间（依赖 flarum/tags）。',
            'group' => 'tags',
            'input' => [
                'query' => ['type' => 'string', 'required' => true],
                'limit' => ['type' => 'integer', 'default' => 20, 'min' => 1, 'max' => 50],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->searchTags($actor, (string) $input['query'], (int) $input['limit']);
    }
}
