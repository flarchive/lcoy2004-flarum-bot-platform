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

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// 任务运行记录：一次「占用」一行。dedupe_key 的全表唯一约束是平台的
// 幂等基石——入队前以 INSERT 方式占用，撞唯一键即说明同一实例已被
// 占用（或已执行过），直接跳过，因此同一 dedupe_key 不可能并发或
// 重复执行。
//
// 状态机：pending（已占用待执行）→ running → success / failed / skipped。
// 失败时的队列重试在同一行上累计 attempts 并刷新 error；重试耗尽由
// Job::failed() 落终态；进程崩溃卡死的行由 tick 清扫器标记失败。
return Migration::createTable(
    'lcoy_bot_task_runs',
    function (Blueprint $table): void {
        $table->increments('id');
        // 任务类型的 key（BotTaskType::getKey()）。
        $table->string('task_key', 100);
        // 执行任务时作为 actor 的机器人用户 ID。
        $table->unsignedInteger('bot_user_id');
        // pending|running|success|failed|skipped
        $table->string('status', 12)->default('pending');
        // 平台或任务类型生成的去重键。唯一索引见下。
        $table->string('dedupe_key', 190);
        // 被占用/开跑/结束的时间（dedupe 与清扫都以它为准）。
        $table->dateTime('claimed_at')->nullable();
        $table->dateTime('started_at')->nullable();
        $table->dateTime('finished_at')->nullable();
        // 队列重试次数（第 N 次尝试）。
        $table->unsignedTinyInteger('attempts')->default(0);
        // 可读的失败/跳过原因；success 时为 null。
        $table->text('error')->nullable();
        // 触发上下文摘要（标量数组 JSON），诊断用，控制体积。
        $table->json('payload')->nullable();

        $table->timestamps();

        // 幂等基石：同一 dedupe_key 永远只有一行。
        $table->unique('dedupe_key', 'lcoy_bot_runs_dedupe_unique');
        // 管理端按任务/状态筛选。
        $table->index(['task_key', 'status'], 'lcoy_bot_runs_task_status');
        // 清扫器扫「过期未完成」、修剪器扫「过期已结束」都走它。
        $table->index('updated_at', 'lcoy_bot_runs_updated');
    }
);
