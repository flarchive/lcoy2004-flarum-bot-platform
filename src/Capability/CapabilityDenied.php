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
use RuntimeException;

/**
 * 机器人账号缺少所需能力。消息面向管理员，可直接进入运行记录。
 */
class CapabilityDenied extends RuntimeException
{
    public static function forAbility(BotTaskType $type, User $actor, string $ability): self
    {
        return new self(sprintf(
            '权限不足：机器人账号「%s」（用户 #%d）缺少任务「%s」（%s）所需的能力「%s」。'
            .'请在后台权限页为机器人所在的分组在「全局（Global）」列授予该能力（受限标签列的权限只对该标签生效），'
            .'并确认机器人账号未被禁言、未因未接受站点强制条款而被降权；或从机器人的任务配置中移除该任务。',
            // 用 username 而非 display_name 访问器：后者依赖仅在应用启动后
            // 初始化的 DisplayNameDriver，报错信息必须随处可用。
            (string) ($actor->username ?? ('#'.$actor->id)),
            $actor->id,
            $type->getKey(),
            $type->getLabel(),
            $ability,
        ));
    }
}
