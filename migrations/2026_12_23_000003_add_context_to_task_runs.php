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

// 运行记录保存完整执行上下文（仅标量与嵌套标量数组）。
// 统一 Drain Job 从数据库领取待执行运行，需要据此重建任务 context；
// 此前 context 只存在于队列 Job 载荷中，job 之外无法执行。
return [
    'up' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->json('context')->nullable();
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('lcoy_bot_task_runs', function (Blueprint $table): void {
            $table->dropColumn('context');
        });
    },
];
