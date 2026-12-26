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

namespace Lcoy\BotPlatform\Run;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;

/**
 * 一次任务运行（占用）的记录。
 *
 * @property int $id
 * @property string $task_key
 * @property int $bot_user_id
 * @property string $status self::STATUS_*
 * @property string $dedupe_key
 * @property Carbon|null $claimed_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property int $attempts
 * @property string|null $error
 * @property array|null $payload
 * @property array|null $context 完整执行上下文（仅标量/嵌套标量数组）
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TaskRun extends AbstractModel
{
    public const TABLE = 'lcoy_bot_task_runs';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $table = self::TABLE;

    public $timestamps = true;

    protected $casts = [
        'bot_user_id' => 'int',
        'attempts' => 'int',
        'claimed_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'payload' => 'array',
        'context' => 'array',
    ];

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_RUNNING,
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
    ];

    /** 终态集合（不再流转；清扫与修剪都以它为准）。 */
    public const FINAL_STATUSES = [
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
    ];

    /**
     * 是否终态（不会再变化；重复投递的 Job 看到终态应直接放弃）。
     */
    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }

    /**
     * 是否可被执行器接手执行：pending（待执行或等待重试），以及历史
     * Job 直接投递时尚未终态的 running。
     */
    public function isExecutable(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_RUNNING], true);
    }
}
