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

/**
 * 单次触发入队的结果（TriggerDispatcher 的返回值）。
 *
 * 四种结局：
 *  - queued    已占用并入队（$run 带运行记录）；
 *  - duplicate 该 dedupe_key 已被占用/执行过（幂等跳过，无需任何动作）；
 *  - invalid   上下文校验失败（$reason 为可读原因，供日志/界面展示）；
 *  - skipped   按调度策略跳过（错过窗口或上一轮未结束），已记录 skipped 运行。
 */
final class DispatchResult
{
    public const QUEUED = 'queued';
    public const DUPLICATE = 'duplicate';
    public const INVALID = 'invalid';
    public const SKIPPED = 'skipped';

    public function __construct(
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly ?TaskRun $run = null,
    ) {
    }

    public function queued(): bool
    {
        return $this->status === self::QUEUED;
    }

    public function skipped(): bool
    {
        return $this->status === self::SKIPPED;
    }
}
