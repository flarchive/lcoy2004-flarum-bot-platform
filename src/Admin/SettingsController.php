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

use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Lcoy\BotPlatform\Console\TickSchedule;
use Lcoy\BotPlatform\Job\BotDrainJob;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * POST /api/bot-platform/settings：读写本扩展设置（tick 开关/频率、
 * 记录保留期、清扫阈值、机器人事件防级联开关）。
 *
 * 平台设置的键是封闭集合（白名单）：管理员只能改这几个键，不开放
 * 任意 settings 键写入。
 */
class SettingsController implements RequestHandlerInterface
{
    /** @var array<string> 平台自有设置键（唯一可经本端点修改的集合） */
    private const SETTING_KEYS = [
        'lcoy-bot-platform.tick.enabled',
        'lcoy-bot-platform.tick.frequency',
        'lcoy-bot-platform.runs.retention_days',
        'lcoy-bot-platform.stale.minutes',
        'lcoy-bot-platform.events.ignore_bot_actors',
        BotDrainJob::CONCURRENCY_KEY,
    ];

    /** @var array<string> 布尔语义的键（其余按整数/字符串处理） */
    private const BOOLEAN_KEYS = [
        'lcoy-bot-platform.tick.enabled',
        'lcoy-bot-platform.events.ignore_bot_actors',
    ];

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $body = (array) $request->getParsedBody();

        $updates = [];

        foreach (self::SETTING_KEYS as $key) {
            if (array_key_exists($key, $body)) {
                $updates[$key] = $body[$key];
            }
        }

        [$normalized, $errors] = $this->normalize($updates);

        if ($errors !== []) {
            return Json::respond(['error' => implode(' ', $errors), 'keys' => $errors], 422);
        }

        foreach ($normalized as $key => $value) {
            $this->settings->set($key, $value);
        }

        // 回显全部平台设置的当前值，方便调用方核对。
        $current = [];

        foreach (self::SETTING_KEYS as $key) {
            $current[$key] = $this->settings->get($key);
        }

        return Json::respond(['settings' => $current]);
    }

    /**
     * 一轮完成校验与归一化，避免「先校验、再按类型重解析」两份逻辑漂移。
     *
     * @param array<string, mixed> $updates
     * @return array{0: array<string, bool|int|string>, 1: array<string, string>} [归一化值, 键 => 错误信息]
     */
    private function normalize(array $updates): array
    {
        $normalized = [];
        $errors = [];

        if (array_key_exists('lcoy-bot-platform.tick.frequency', $updates)) {
            $frequency = $updates['lcoy-bot-platform.tick.frequency'];
            $allowed = array_keys(TickSchedule::FREQUENCY_MINUTES);

            // 先判类型再比对，避免数组等脏值触发 Array to string conversion 警告。
            if (! is_string($frequency) || ! in_array($frequency, $allowed, true)) {
                $errors['lcoy-bot-platform.tick.frequency'] = '频率只支持 '.implode('/', $allowed).'。';
            } else {
                $normalized['lcoy-bot-platform.tick.frequency'] = $frequency;
            }
        }

        foreach (self::BOOLEAN_KEYS as $key) {
            if (! array_key_exists($key, $updates)) {
                continue;
            }

            // 严格解析，避免 "false" 被 (bool) 当成 true。
            $value = Input::bool($updates[$key]);

            if ($value === null) {
                $errors[$key] = '必须是布尔值（true/false）。';
            } else {
                $normalized[$key] = $value;
            }
        }

        foreach (['lcoy-bot-platform.runs.retention_days', 'lcoy-bot-platform.stale.minutes'] as $key) {
            if (! array_key_exists($key, $updates)) {
                continue;
            }

            // 严格整数校验："3abc"、"3.5" 之类不能被 (int) 静默截断后接受，
            // 布尔值（filter_var 会把 true 当成 1）同样拒绝。
            $value = Input::positiveInt($updates[$key]);

            if ($value === null) {
                $errors[$key] = '必须是不小于 1 的整数。';
            } else {
                $normalized[$key] = $value;
            }
        }

        // 并发数：范围与 BotDrainJob 的常量保持一致。
        $ranges = [
            BotDrainJob::CONCURRENCY_KEY => [
                BotDrainJob::CONCURRENCY_MIN,
                BotDrainJob::CONCURRENCY_MAX,
            ],
        ];

        foreach ($ranges as $key => [$min, $max]) {
            if (! array_key_exists($key, $updates)) {
                continue;
            }

            $value = Input::intInRange($updates[$key], $min, $max);

            if ($value === null) {
                $errors[$key] = sprintf('必须是 %d..%d 的整数。', $min, $max);
            } else {
                $normalized[$key] = $value;
            }
        }

        return [$normalized, $errors];
    }
}
