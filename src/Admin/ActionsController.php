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

namespace Lcoy\BotPlatform\Admin;

use Flarum\Http\RequestUtil;
use Lcoy\BotPlatform\Action\BotActionRegistry;
use Lcoy\BotPlatform\Task\TaskSourceResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 动作目录：列出全部已注册的扩展动作（名称、描述、输入 schema、能力、来源扩展）。
 */
class ActionsController implements RequestHandlerInterface
{
    public function __construct(
        private readonly BotActionRegistry $actions,
        private readonly TaskSourceResolver $sources,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $rows = [];

        foreach ($this->actions->descriptors() as $row) {
            $row['source'] = $this->sources->resolve($row['provider']);
            $rows[] = $row;
        }

        return Json::respond([
            'rows' => $rows,
            'total' => count($rows),
        ]);
    }
}
