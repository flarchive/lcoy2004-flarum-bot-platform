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

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Lcoy\BotPlatform\Action\BotActionRegistry;
use Lcoy\BotPlatform\Contracts\BotActionHandler;
use Lcoy\BotPlatform\Contracts\BotActionProvider;

/**
 * 扩展注册器：让其他扩展把自己的 BotActionHandler 注册进机器人动作目录。
 *
 * 用法（第三方扩展 extend.php）：
 *
 *     use Flarum\Extend;
 *     use Lcoy\BotPlatform\Extend\BotActions;
 *
 *     return [
 *         (new BotActions())->add(BlogActions::class),
 *     ];
 *
 * 加载顺序无关：通过 Container::extend() 向 'lcoy.bot-platform.action-handlers'
 * 追加条目；bot-platform 未启用时该绑定无人读取，不产生副作用。
 *
 * 优先级：第三方默认 100，高于内置 Provider 的 0，可用于显式覆盖内置动作
 * （覆盖会记 warning）；相同优先级重名会 fail-fast 抛 RuntimeException。
 */
class BotActions implements ExtenderInterface
{
    /** @var array<int, array{class: class-string<BotActionHandler>, priority: int, allowReserved: bool}> */
    private array $entries = [];

    /**
     * 注册一个动作类，或一个暴露多动作的 Provider 类。
     *
     * @param class-string<BotActionHandler|BotActionProvider> $handlerClass
     * @param int $priority 数值越大优先级越高；默认 BotActionRegistry::DEFAULT_PRIORITY
     */
    public function add(string $handlerClass, int $priority = BotActionRegistry::DEFAULT_PRIORITY): self
    {
        if (! is_a($handlerClass, BotActionHandler::class, true)
            && ! is_a($handlerClass, BotActionProvider::class, true)) {
            throw new \RuntimeException(sprintf(
                '[bot-platform] %s 必须实现 %s 或 %s 才能注册为机器人动作。',
                $handlerClass,
                BotActionHandler::class,
                BotActionProvider::class
            ));
        }

        $this->entries[] = [
            'class' => $handlerClass,
            'priority' => $priority,
            'allowReserved' => false,
        ];

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        if ($this->entries === []) {
            return;
        }

        $entries = $this->entries;

        $container->extend('lcoy.bot-platform.action-handlers', static function (array $existing) use ($entries): array {
            return array_merge($existing, $entries);
        });
    }
}
