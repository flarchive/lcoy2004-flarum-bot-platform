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

namespace Lcoy\BotPlatform\Contracts;

/**
 * 可选的多动作提供者契约：一个类集中暴露同一领域/扩展的多个动作。
 *
 * 适合一个扩展要注册很多动作、不想为每个动作单独建类的场景。
 * 平台内置适配（tags/likes/messages/byobu）也通过它注册。
 *
 * 用法：在 extend.php 用 `(new BotActions())->add(YourProvider::class)` 注册，
 * 注册表会展开 handlers() 返回的每个 BotActionHandler（各自独立校验名称与冲突）。
 */
interface BotActionProvider
{
    /**
     * @return array<int, BotActionHandler>
     */
    public function handlers(): array;
}
