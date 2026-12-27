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

namespace Lcoy\BotPlatform\Capability;

use Flarum\User\User;
use Lcoy\BotPlatform\Task\BotTaskType;

/**
 * 能力守卫：任务执行前，以机器人账号为 actor 逐项走 Flarum 原生
 * 授权（User::can → Gate → 分组权限/策略）。任何一项被拒即抛出
 * CapabilityDenied——任务失败、记录可读错误，绝不绕过授权直接写库。
 */
class CapabilityGuard
{
    public function assert(User $actor, BotTaskType $type, array $context): void
    {
        foreach ($type->getRequiredCapabilities() as $ability) {
            if (! $actor->can($ability, $type->capabilityArguments($ability, $context))) {
                throw CapabilityDenied::forAbility($type, $actor, $ability);
            }
        }
    }
}
