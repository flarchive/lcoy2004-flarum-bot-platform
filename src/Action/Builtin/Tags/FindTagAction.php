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

final class FindTagAction extends BuiltinAction
{
    public function name(): string
    {
        return 'tags:find';
    }

    public function describe(): array
    {
        return [
            'label' => '查询单个标签',
            'description' => '按 ID 或 slug 取单个标签，不存在返回 null（依赖 flarum/tags）。',
            'group' => 'tags',
            'input' => [
                'tag' => ['type' => 'string', 'required' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->findTag($actor, (string) $input['tag']);
    }
}
