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

final class ListTagsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:list';
    }

    public function describe(): array
    {
        return [
            'label' => '列出标签',
            'description' => '列出机器人可见的标签，可带 JSON:API 查询参数（依赖 flarum/tags）。',
            'group' => 'tags',
            'input' => [
                'queryParams' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->listTags($actor, (array) $input['queryParams']);
    }
}
