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

// 运行记录筛选索引：管理端按任务 / 状态筛选运行记录并按 id 倒序分页
// （RunsController），原来只有 (task_key, status) 复合索引，单列筛选 +
// ORDER BY id DESC 会走 filesort。补 (task_key, id) 与 (status, id) 让
// 大规模运行记录下的翻页保持索引扫描。
return [
    'up' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->index(['task_key', 'id'], 'lcoy_bot_runs_task_id');
            $table->index(['status', 'id'], 'lcoy_bot_runs_status_id');
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->dropIndex('lcoy_bot_runs_task_id');
            $table->dropIndex('lcoy_bot_runs_status_id');
        });
    },
];
