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

namespace Lcoy\BotPlatform\Action\Builtin\Likes;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\Builtin\BuiltinAction;
use Lcoy\BotPlatform\Contracts\ActionContext;

final class LikePostAction extends BuiltinAction
{
    public function name(): string
    {
        return 'likes:post.like';
    }

    public function describe(): array
    {
        return [
            'label' => '点赞 / 取消点赞',
            'description' => '对帖子点赞或取消点赞（依赖 flarum/likes）。',
            'group' => 'likes',
            'input' => [
                'postId' => ['type' => 'integer', 'required' => true],
                'liked' => ['type' => 'boolean', 'default' => true],
            ],
        ];
    }

    public function handle(User $actor, array $input, ActionContext $context): mixed
    {
        return $this->actions->likePost($actor, (int) $input['postId'], (bool) $input['liked']);
    }
}
