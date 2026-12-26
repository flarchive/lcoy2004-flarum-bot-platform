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
use Lcoy\BotPlatform\Task\TaskSourceResolver;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /api/bot-platform/tasks：当前注册的全部任务类型（含其他扩展
 * 经 BotTaskTypes 注册的）。管理员据此了解每个任务需要授予机器人
 * 分组哪些能力，以及 task_config 需要哪些字段。
 *
 * `source` 字段标明任务来自哪个扩展——扩展是否成功加载，看这里即可。
 */
class TasksController implements RequestHandlerInterface
{
    public function __construct(
        private readonly TaskTypeRegistry $registry,
        private readonly TaskSourceResolver $sources,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $items = [];

        foreach ($this->registry->descriptors() as $descriptor) {
            $items[] = [
                ...$descriptor,
                'source' => $this->sources->resolve($descriptor['provider']),
            ];
        }

        return Json::respond(['rows' => $items, 'total' => count($items)]);
    }
}
