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
use Lcoy\BotPlatform\Run\TaskRun;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /api/bot-platform/runs：任务运行记录的分页视图，支持按任务/
 * 状态/机器人筛选。失败原因（error 列）对管理员直读，用于诊断。
 */
class RunsController implements RequestHandlerInterface
{
    private const PER_PAGE = 20;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));

        $query = TaskRun::query();

        // 筛选值一律白名单校验：查询参数不可信，未知值按“不筛选”处理。
        $taskKey = isset($params['task']) && is_string($params['task']) ? $params['task'] : null;

        if ($taskKey !== null) {
            $query->where(TaskRun::TABLE.'.task_key', $taskKey);
        }

        $status = isset($params['status']) && is_string($params['status'])
            && in_array($params['status'], TaskRun::STATUSES, true)
            ? $params['status']
            : null;

        if ($status !== null) {
            $query->where(TaskRun::TABLE.'.status', $status);
        }

        $botUserId = isset($params['bot']) ? (int) $params['bot'] : 0;

        if ($botUserId > 0) {
            $query->where(TaskRun::TABLE.'.bot_user_id', $botUserId);
        }

        // COUNT 不带 ORDER BY，排序只用于当前页查询。
        $total = (clone $query)->toBase()->count();
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));

        // 页码越界时回落到最后一页，避免管理员看到空表。
        $page = min($page, $pageCount);

        // 不取 context：执行上下文可能很大，列表页用不到。
        $rows = $query
            ->orderByDesc(TaskRun::TABLE.'.id')
            ->forPage($page, self::PER_PAGE)
            ->get([
                TaskRun::TABLE.'.id',
                TaskRun::TABLE.'.task_key',
                TaskRun::TABLE.'.bot_user_id',
                TaskRun::TABLE.'.status',
                TaskRun::TABLE.'.dedupe_key',
                TaskRun::TABLE.'.attempts',
                TaskRun::TABLE.'.error',
                TaskRun::TABLE.'.payload',
                TaskRun::TABLE.'.claimed_at',
                TaskRun::TABLE.'.started_at',
                TaskRun::TABLE.'.finished_at',
            ]);

        $items = [];

        foreach ($rows as $row) {
            /** @var TaskRun $row */
            $items[] = [
                'id' => (int) $row->id,
                'taskKey' => (string) $row->task_key,
                'botUserId' => (int) $row->bot_user_id,
                'status' => (string) $row->status,
                'dedupeKey' => (string) $row->dedupe_key,
                'attempts' => (int) $row->attempts,
                'error' => $row->error,
                'payload' => $row->payload,
                'claimedAt' => $row->claimed_at?->format('Y-m-d H:i:s'),
                'startedAt' => $row->started_at?->format('Y-m-d H:i:s'),
                'finishedAt' => $row->finished_at?->format('Y-m-d H:i:s'),
            ];
        }

        return Json::respond([
            'rows' => $items,
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
        ]);
    }
}
