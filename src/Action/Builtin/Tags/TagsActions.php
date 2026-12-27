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

use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Contracts\BotActionProvider;

/**
 * 内置适配：flarum/tags（优先级 0 的基线实现，第三方可用更高优先级覆盖同名动作）。
 */
final class TagsActions implements BotActionProvider
{
    public function __construct(private readonly BotAction $actions)
    {
    }

    public function handlers(): array
    {
        return [
            new SetDiscussionTagsAction($this->actions),
            new AddDiscussionTagsAction($this->actions),
            new RemoveDiscussionTagsAction($this->actions),
            new DiscussionTagsAction($this->actions),
            new ListTagsAction($this->actions),
            new SearchTagsAction($this->actions),
            new FindTagAction($this->actions),
            new DiscussionsByTagAction($this->actions),
        ];
    }
}
