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

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// 索引优化：
//   - RunStats 的 GROUP BY status + 时间窗条件求和改为覆盖索引
//     (status, created_at)，避免回表；
//   - RunsController 同时按 task + status 筛选并按 id 倒序分页，原
//     (task_key, status) 仍要 filesort，升级为 (task_key, status, id)。
return [
    'up' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->index(['status', 'created_at'], 'lcoy_bot_runs_status_created');
            $table->dropIndex('lcoy_bot_runs_task_status');
            $table->index(['task_key', 'status', 'id'], 'lcoy_bot_runs_task_status_id');
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->dropIndex('lcoy_bot_runs_task_status_id');
            $table->index(['task_key', 'status'], 'lcoy_bot_runs_task_status');
            $table->dropIndex('lcoy_bot_runs_status_created');
        });
    },
];
