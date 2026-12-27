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

namespace Lcoy\BotPlatform\Console;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Console\Scheduling\Event;

/**
 * tick 调度配置器（invokable，经容器解析获得构造注入）。
 *
 * 每次 `php flarum schedule:run` 启动时都会重新解析本类并应用到新
 * 的调度事件上，因此这里读到的设置永远是最新值——管理员调整频率
 * 后下一个分钟生效，无需任何重启。
 *
 * 设置值 lcoy-bot-platform.tick.frequency：
 *   minute | 5min | 10min | 15min | 30min | hour
 * 注意：任务 cron 的粒度不得粗于 tick 频率，见 README。
 */
class TickSchedule
{
    /**
     * 设置值 → tick 周期（分钟）。tick 也用它判断到期实例是否已错过。
     *
     * @var array<string, int>
     */
    public const FREQUENCY_MINUTES = [
        'minute' => 1,
        '5min' => 5,
        '10min' => 10,
        '15min' => 15,
        '30min' => 30,
        'hour' => 60,
    ];

    /**
     * 设置值 → 调度频率。常量表达式不允许放闭包，用静态方法构造。
     *
     * @return array<string, callable(Event): void>
     */
    private static function frequencies(): array
    {
        return [
            'minute' => static fn (Event $event) => $event->everyMinute(),
            '5min' => static fn (Event $event) => $event->everyFiveMinutes(),
            '10min' => static fn (Event $event) => $event->everyTenMinutes(),
            '15min' => static fn (Event $event) => $event->everyFifteenMinutes(),
            '30min' => static fn (Event $event) => $event->everyThirtyMinutes(),
            'hour' => static fn (Event $event) => $event->hourly(),
        ];
    }

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function __invoke(Event $event): void
    {
        $frequency = (string) $this->settings->get('lcoy-bot-platform.tick.frequency', 'minute');

        // 未知设置值回落到每分钟：宁可多空转一次轻量 tick。
        (self::frequencies()[$frequency] ?? self::frequencies()['minute'])($event);

        // 同一时刻只允许一个 tick 实例；tick 本身必须秒级返回。
        // 互斥锁最多保留 5 分钟：进程若被强杀来不及释放，也不至于像默认
        // 1440 分钟那样把整个心跳阻塞一天。
        $event->withoutOverlapping(5);
    }
}
