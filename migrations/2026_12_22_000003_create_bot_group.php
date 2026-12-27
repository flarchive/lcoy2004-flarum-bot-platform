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

use Carbon\Carbon;
use Flarum\Settings\DatabaseSettingsRepository;
use Illuminate\Database\Schema\Builder;

// 自动创建 Bot 分组：扩展启用并执行 `php flarum migrate` 后即就绪，
// 管理员不需要额外运行任何命令（早期版本要求手动执行 bot-platform:setup）。
//
// 幂等：已配置的 group_id 有效、或已存在同名隐藏分组时直接复用。
// 刻意不授予任何权限——分组只是权限载体，授什么由管理员在权限页决定。
return [
    'up' => function (Builder $schema): void {
        $db = $schema->getConnection();
        $settings = new DatabaseSettingsRepository($db);

        $configuredId = (int) $settings->get('lcoy-bot-platform.group_id', 0);

        if ($configuredId > 0 && $db->table('groups')->where('id', $configuredId)->exists()) {
            return;
        }

        $existing = $db->table('groups')
            ->where('name_singular', 'Bots')
            ->where('is_hidden', true)
            ->first();

        if ($existing !== null) {
            $groupId = (int) $existing->id;
        } else {
            $now = Carbon::now();

            $groupId = (int) $db->table('groups')->insertGetId([
                'name_singular' => 'Bots',
                'name_plural' => 'Bots',
                'is_hidden' => true,
                'color' => '#2f4f4f',
                'icon' => 'fas fa-robot',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $settings->set('lcoy-bot-platform.group_id', (string) $groupId);
    },

    'down' => function (Builder $schema): void {
        // 不删除分组：可能已有机器人加入，删组会连带丢失成员关系与授权。
        // 需要清理时由管理员手动在后台删除即可。
    },
];
