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

use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Contracts\BotActionProvider;

/**
 * 内置适配：fof/byobu 私密讨论（优先级 0 基线，可被第三方更高优先级覆盖）。
 */
final class ByobuActions implements BotActionProvider
{
    public function __construct(private readonly BotAction $actions)
    {
    }

    public function handlers(): array
    {
        return [
            new StartPrivateDiscussionAction($this->actions),
            new PrivateDiscussionsAction($this->actions),
            new DiscussionRecipientsAction($this->actions),
            new AddPrivateRecipientsAction($this->actions),
            new RemovePrivateRecipientsAction($this->actions),
            new MakeDiscussionPublicAction($this->actions),
        ];
    }
}
