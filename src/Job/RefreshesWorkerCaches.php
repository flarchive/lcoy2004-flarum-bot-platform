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

namespace Lcoy\BotPlatform\Job;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Lcoy\BotPlatform\Bot\BotAccountService;

/**
 * 队列 worker 是长驻进程：每个 Job 开始前丢弃设置与机器人账号的进程内
 * 快照，保证管理员刚保存的配置能立刻被本次执行读到。
 */
trait RefreshesWorkerCaches
{
    private function forgetStaleCaches(Container $container): void
    {
        if ($container instanceof IlluminateContainer) {
            $container->forgetInstance(SettingsRepositoryInterface::class);
        }

        if ($container->bound('cache.settings')) {
            $container->make('cache.settings')->forget('flarum:settings');
        }

        $container->make(BotAccountService::class)->flush();
    }
}
