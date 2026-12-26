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

namespace Lcoy\BotPlatform\Extend;

use Flarum\Extension\Extension;
use Flarum\Extend\ExtenderInterface;
use Illuminate\Contracts\Container\Container;
use Lcoy\BotPlatform\Task\BotTaskType;

/**
 * 平台扩展点：其他扩展在自己的 extend.php 中注册新的机器人任务类型。
 *
 * 用法：
 *
 *     (new \Lcoy\BotPlatform\Extend\BotTaskTypes())
 *         ->add(MyGreetingTask::class)
 *         ->add(MyDigestTask::class),
 *
 * 实现上只是向容器绑定 'lcoy.bot-platform.task-classes' 追加类名。
 * Laravel 的 Container::extend() 对尚未注册的绑定会先记录、注册后再
 * 应用，因此本扩展与 bot-platform 的加载顺序无关；bot-platform 未启用
 * 时追加也不会产生任何副作用。
 */
class BotTaskTypes implements ExtenderInterface
{
    /** @var array<class-string<BotTaskType>> */
    private array $classes = [];

    /**
     * 注册一个任务类型。该类会被容器解析，允许构造函数注入。
     *
     * @param class-string<BotTaskType> $taskClass
     */
    public function add(string $taskClass): self
    {
        if (! is_a($taskClass, BotTaskType::class, true)) {
            throw new \RuntimeException(sprintf(
                '[bot-platform] %s 必须实现 %s 才能注册为任务类型。',
                $taskClass,
                BotTaskType::class,
            ));
        }

        $this->classes[] = $taskClass;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        if ($this->classes === []) {
            return;
        }

        $container->extend('lcoy.bot-platform.task-classes', function (array $existing): array {
            // array_merge 而非加号：后者会静默丢弃后续扩展的同名类。
            return array_merge($existing, $this->classes);
        });
    }
}
