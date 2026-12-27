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

namespace Lcoy\BotPlatform\Admin;

/**
 * 管理端点共用的严格入参解析。
 *
 * 不用 (int) / (bool) 强制转换：那会让 "12abc" 变成 12、字符串 "false"
 * 变成 true。统一经 filter_var 严格解析，并显式拒绝布尔值（filter_var
 * 会把 true 当成 1，误伤 1 号用户 / 1 号权重）。
 */
final class Input
{
    /**
     * 严格解析布尔值；无法识别（如 null、"abc"、数组）时返回 null。
     */
    public static function bool(mixed $value): ?bool
    {
        // filter_var 会把 null 当成空串解析为 false，这里显式拒绝缺失/非标量。
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed === null ? null : (bool) $parsed;
    }

    /**
     * 严格解析正整数；非法输入返回 null。
     */
    public static function positiveInt(mixed $value): ?int
    {
        return self::intInRange($value, 1);
    }

    /**
     * 严格解析指定范围内的整数；非法输入返回 null。
     */
    public static function intInRange(mixed $value, int $min, ?int $max = null): ?int
    {
        // 只接受整数/字符串：显式拒绝布尔、浮点、数组等，避免静默转换。
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $options = ['min_range' => $min];

        if ($max !== null) {
            $options['max_range'] = $max;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => $options]);

        return $parsed === false ? null : (int) $parsed;
    }
}
