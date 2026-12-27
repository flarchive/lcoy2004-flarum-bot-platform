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

// 机器人账号注册表：一行 = 一个被平台接管的普通 Flarum 用户。
// 机器人账号就是普通用户（不另建用户系统），这里的「注册」只是平台
// 对该用户 ID 的接管声明：是否启用、人格/备注文本、每个任务类型
// 的启用状态与配置。静态配置全部存这里，与运行状态（task_runs）分离。
return Migration::createTable(
    'lcoy_bot_accounts',
    function (Blueprint $table): void {
        $table->increments('id');
        // 被接管的用户 ID。机器人以该用户身份走 Flarum 原生授权。
        $table->unsignedInteger('user_id');
        $table->boolean('is_enabled')->default(true);
        // 人格/备注文本：任务类型可自由解读（提示词、行为风格说明等）。
        $table->text('persona')->nullable();
        // JSON：{ "<task_key>": { ...配置... } }。
        // 键存在即代表该任务对该机器人启用；不存在即不启用。
        // 核心不解析任务配置的内容，由任务类型自行校验。
        $table->json('task_config')->nullable();
        $table->timestamps();

        // 一个用户只能被注册为机器人一次；join users 时用它定位账号。
        $table->unique('user_id', 'lcoy_bot_accounts_user_unique');
    }
);
