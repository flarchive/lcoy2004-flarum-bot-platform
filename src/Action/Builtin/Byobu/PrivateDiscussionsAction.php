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

final class PrivateDiscussionsAction extends BuiltinAction
{
    public function name(): string
    {
        return 'byobu:discussion.list';
    }

    public function describe(): array
    {
        return [
            'label' => '列出私密讨论',
            'description' => '列出机器人可见的私密讨论（依赖 fof/byobu）。',
            'group' => 'byobu',
            'input' => [
                'queryParams' => ['type' => 'array', 'default' => []],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->privateDiscussions($actor, (array) $input['queryParams']);
    }
}
