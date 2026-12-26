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

// 调度优先级从三档枚举（1 低 / 2 普通 / 3 高）升级为 1..100 连续权重：
// 权重越大越先占用并发槽位。旧数据按语义等价映射（低仍是最低、普通居
// 中、高最高），绝不翻转；列默认值同步改为 50。
return [
    'up' => function (Builder $schema): void {
        // 1 低 → 1；2 普通（含列默认值兜底的旧 NULL/越界脏数据）→ 50；3 高 → 100。
        // 未设置（NULL）的记录保持 NULL：weight() 在读取时回落默认 50。
        $schema->getConnection()->table('lcoy_bot_accounts')
            ->where('priority', 2)
            ->update(['priority' => 50]);
        $schema->getConnection()->table('lcoy_bot_accounts')
            ->where('priority', 3)
            ->update(['priority' => 100]);

        $schema->table('lcoy_bot_accounts', function (Blueprint $table): void {
            $table->integer('priority')->default(50)->change();
        });
    },
    'down' => function (Builder $schema): void {
        // 回滚为三档枚举：区间折叠到最近档位（1..25→1 低，26..75→2 普通，76..100→3 高）。
        $schema->getConnection()->table('lcoy_bot_accounts')
            ->whereBetween('priority', [1, 25])
            ->update(['priority' => 1]);
        $schema->getConnection()->table('lcoy_bot_accounts')
            ->whereBetween('priority', [26, 75])
            ->update(['priority' => 2]);
        $schema->getConnection()->table('lcoy_bot_accounts')
            ->where('priority', '>=', 76)
            ->update(['priority' => 3]);

        $schema->table('lcoy_bot_accounts', function (Blueprint $table): void {
            $table->integer('priority')->default(2)->change();
        });
    },
];
