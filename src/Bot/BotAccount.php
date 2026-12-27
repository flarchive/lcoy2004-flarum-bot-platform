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

namespace Lcoy\BotPlatform\Bot;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 机器人账号注册表中的一行：对某个普通 Flarum 用户的平台接管声明。
 *
 * @property int $id
 * @property int $user_id
 * @property bool $is_enabled
 * @property int $priority 调度权重：1..100，越大越先占用并发槽位（默认 50）
 * @property string|null $persona
 * @property array|null $task_config {<task_key>: array}
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
class BotAccount extends AbstractModel
{
    public const TABLE = 'lcoy_bot_accounts';

    /** 调度权重下限：同批触发时权重越大越先占用并发槽位。 */
    public const WEIGHT_MIN = 1;

    /** 调度权重上限。 */
    public const WEIGHT_MAX = 100;

    /** 默认权重（居中）：未设置/脏数据/列默认值都按它处理。 */
    public const WEIGHT_DEFAULT = 50;

    protected $table = self::TABLE;

    public $timestamps = true;

    protected $casts = [
        'is_enabled' => 'bool',
        'priority' => 'int',
        'task_config' => 'array',
    ];

    /**
     * 把任意输入收敛到 1..100（越界、脏数据、旧记录都按合法权重处理）。
     */
    public static function normalizeWeight(int $weight): int
    {
        return max(self::WEIGHT_MIN, min(self::WEIGHT_MAX, $weight));
    }

    /**
     * 归一化后的调度权重（1..100；空值回落默认 50）。
     */
    public function weight(): int
    {
        return self::normalizeWeight((int) ($this->priority ?? self::WEIGHT_DEFAULT));
    }

    /**
     * 任务类型 key 是否对该机器人启用。
     *
     * 约定「键存在即启用」：管理员把 task_key 加进 task_config 即启用，
     * 删除键即禁用；值为空数组 {} 表示启用但全部使用默认配置。
     * task_config 为 null/空表示未启用任何任务。
     */
    public function taskEnabled(string $taskKey): bool
    {
        return array_key_exists($taskKey, (array) $this->task_config);
    }

    /**
     * 任务配置（bot_config 中该任务 key 下的数组；未配置为空数组）。
     *
     * @return array<string, mixed>
     */
    public function taskConfig(string $taskKey): array
    {
        $config = (array) $this->task_config;

        $value = $config[$taskKey] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
