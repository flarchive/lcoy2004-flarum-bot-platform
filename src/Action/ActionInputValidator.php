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

namespace Lcoy\BotPlatform\Action;

/**
 * 扩展动作输入校验器：按 describe()['input'] 的轻量 schema 校验并填充默认值。
 *
 * 从 BotActionRegistry 抽离，保持注册表只负责发现/协调/调用，
 * 校验规则可独立测试与演进。
 *
 * 支持类型：string / text / integer / number / boolean / select / array；
 * 支持约束：required / default / enum / min / max。
 * 未知类型不拦截（留给扩展自校验），保证契约向前兼容。
 */
class ActionInputValidator
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $input
     * @return array<string, mixed> 填充默认值并归一化后的输入
     *
     * @throws BotActionFailed 校验失败（聚合所有错误，消息含动作名）
     */
    public function validate(string $actionName, array $schema, array $input): array
    {
        $errors = [];

        foreach ($schema as $field => $rules) {
            if (! is_string($field) || $field === '' || ! is_array($rules)) {
                continue;
            }

            if (! array_key_exists($field, $input)) {
                if (! array_key_exists('default', $rules)) {
                    if (! empty($rules['required'])) {
                        $errors[] = "缺少必填参数 {$field}";
                    }

                    continue;
                }

                // 默认值也必须走完整校验与归一化，避免默认值与 schema 不一致。
                $input[$field] = $rules['default'];
            }

            $value = $input[$field];

            if ($value === null) {
                if (! empty($rules['required'])) {
                    $errors[] = "参数 {$field} 不能为空";
                }

                continue;
            }

            $type = is_string($rules['type'] ?? null) ? $rules['type'] : null;

            if ($type !== null) {
                [$ok, $normalized] = $this->checkType($type, $value);

                if (! $ok) {
                    $errors[] = "参数 {$field} 必须是 {$type} 类型";

                    continue;
                }

                if ($normalized !== null) {
                    $value = $normalized;
                    $input[$field] = $value;
                }
            }

            if (isset($rules['enum']) && is_array($rules['enum']) && $rules['enum'] !== []
                && ! in_array($value, $rules['enum'], true)) {
                $allowed = array_map(
                    static fn (mixed $item): string => is_scalar($item) ? (string) $item : gettype($item),
                    $rules['enum']
                );
                $errors[] = sprintf('参数 %s 必须是以下值之一：%s', $field, implode('/', $allowed));

                continue;
            }

            if (array_key_exists('min', $rules) || array_key_exists('max', $rules)) {
                $measure = is_string($value)
                    ? mb_strlen($value)
                    : ((is_int($value) || is_float($value)) ? $value : null);

                if ($measure !== null) {
                    if (array_key_exists('min', $rules) && is_numeric($rules['min']) && $measure < $rules['min']) {
                        $errors[] = sprintf('参数 %s 不能小于 %s', $field, (string) $rules['min']);
                    }

                    if (array_key_exists('max', $rules) && is_numeric($rules['max']) && $measure > $rules['max']) {
                        $errors[] = sprintf('参数 %s 不能大于 %s', $field, (string) $rules['max']);
                    }
                }
            }
        }

        if ($errors !== []) {
            throw new BotActionFailed(sprintf('动作 %s 输入校验失败：%s', $actionName, implode('；', $errors)));
        }

        return $input;
    }

    /**
     * @return array{0: bool, 1: mixed} [是否通过, 归一化后的值（null 表示保持原值）]
     */
    private function checkType(string $type, mixed $value): array
    {
        switch ($type) {
            case 'string':
            case 'text':
                return [is_string($value), null];
            case 'integer':
                if (is_int($value)) {
                    return [true, null];
                }

                if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
                    return [true, (int) trim($value)];
                }

                return [false, null];
            case 'number':
                if (is_int($value) || is_float($value)) {
                    return [true, null];
                }

                if (is_string($value) && is_numeric(trim($value))) {
                    return [true, (float) trim($value)];
                }

                return [false, null];
            case 'boolean':
                return [is_bool($value), null];
            case 'select':
                return [is_string($value) || is_int($value), null];
            case 'array':
                return [is_array($value), null];
            default:
                // 未知类型留给扩展自行校验，保证契约可向前扩展。
                return [true, null];
        }
    }
}
