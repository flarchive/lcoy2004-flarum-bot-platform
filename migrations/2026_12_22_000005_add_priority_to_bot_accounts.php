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

// 机器人调度优先级：1 低 / 2 普通（默认） / 3 高。
// 入队时映射到 Laravel 原生队列名：bot-low / default / bot-high。
return [
    'up' => function (Builder $schema): void {
        $schema->table('lcoy_bot_accounts', function (Blueprint $table): void {
            $table->integer('priority')->default(2);
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('lcoy_bot_accounts', function (Blueprint $table): void {
            $table->dropColumn('priority');
        });
    },
];
