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

// 性能索引：与查询模式一一对应。
//   - (status, updated_at)：tick 的卡死清扫与每日修剪都按状态 + 时间过滤；
//   - (bot_user_id, id)：管理面板按机器人筛选运行记录并按 id 倒序分页。
return [
    'up' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->index(['status', 'updated_at'], 'lcoy_bot_runs_status_updated');
            $table->index(['bot_user_id', 'id'], 'lcoy_bot_runs_bot_id');
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->dropIndex('lcoy_bot_runs_status_updated');
            $table->dropIndex('lcoy_bot_runs_bot_id');
        });
    },
];
