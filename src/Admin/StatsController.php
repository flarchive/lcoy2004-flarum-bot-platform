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

use Lcoy\BotPlatform\Run\RunStats;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /api/bot-platform/stats：平台运行统计快照。
 *
 * 供运维监控与其他扩展拉取：任务/机器人规模、近 24h 与近 7 天的
 * 运行计数（按状态）、7 天成功率、保留期内全量计数。
 */
class StatsController extends AdminController
{
    public function __construct(
        private readonly RunStats $stats,
    ) {
    }

    protected function handleAsAdmin(ServerRequestInterface $request): ResponseInterface
    {
        return Json::respond($this->stats->snapshot());
    }
}
