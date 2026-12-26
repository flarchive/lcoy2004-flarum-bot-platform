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

namespace Lcoy\BotPlatform\Bot;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Bot 分组的自动维护。
 *
 * 设计目标：管理员**不需要**执行任何命令来准备分组。
 *
 *  - 扩展启用并迁移时，迁移会自动创建隐藏的 Bot 分组（见
 *    migrations/…_create_bot_group.php）；
 *  - 本服务是幂等兜底：面板打开、添加机器人时都会 ensure()，
 *    即便迁移没跑或分组被误删，也会自动补齐；
 *  - 添加机器人时自动把该用户加入分组，管理员只需再按任务要求
 *    授予一次权限即可。
 *
 * 全程不授予任何权限：分组只是权限的载体，授什么由管理员决定。
 */
class BotGroupService
{
    public const SETTING_KEY = 'lcoy-bot-platform.group_id';

    public const NAME = 'Bots';

    public const COLOR = '#2f4f4f';

    public const ICON = 'fas fa-robot';

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * 取当前配置的分组（指向的分组不存在时返回 null）。
     */
    public function configured(): ?Group
    {
        $id = (int) $this->settings->get(self::SETTING_KEY, 0);

        if ($id <= 0) {
            return null;
        }

        return Group::find($id);
    }

    /**
     * 确保 Bot 分组存在并记录到设置，返回该分组。
     *
     * 查找顺序：已配置的 ID → 同名隐藏分组 → 新建。全过程幂等。
     */
    public function ensure(): Group
    {
        $configuredId = (int) $this->settings->get(self::SETTING_KEY, 0);
        $group = $configuredId > 0 ? Group::find($configuredId) : null;

        if ($group === null) {
            $group = Group::query()
                ->where('name_singular', self::NAME)
                ->where('is_hidden', true)
                ->first();
        }

        if ($group === null) {
            $group = new Group();
            $group->name_singular = self::NAME;
            $group->name_plural = self::NAME;
            $group->is_hidden = true;
            $group->color = self::COLOR;
            $group->icon = self::ICON;
            $group->save();
        }

        if ($configuredId !== (int) $group->id) {
            $this->settings->set(self::SETTING_KEY, (string) $group->id);
        }

        return $group;
    }

    /**
     * 把用户加入 Bot 分组（幂等）。返回是否新增了成员关系。
     *
     * 用 insertOrIgnore 一次完成「不存在才插入」：省掉先 SELECT exists
     * 再 INSERT 的两次往返，并发插入同一成员时由 group_user 复合主键
     * 保证幂等。
     */
    public function addUser(int $userId): bool
    {
        $group = $this->ensure();
        $users = $group->users();

        $inserted = $users->getConnection()
            ->table($users->getTable())
            ->insertOrIgnore([
                'user_id' => $userId,
                'group_id' => $group->id,
                // group_user.created_at 由 Flarum 2022 迁移加入；显式提供以兼容
                // 关闭了模型时间戳的连接。
                'created_at' => Carbon::now(),
            ]);

        return $inserted > 0;
    }

    /**
     * 把用户移出 Bot 分组（幂等）。返回是否真的移除了成员关系。
     *
     * 注销机器人时调用：否则该用户会留着 Bots 分组的权限，
     * 变成「已不是机器人却仍具备机器人能力」的隐患。
     */
    public function removeUser(int $userId): bool
    {
        $group = $this->configured();

        if ($group === null) {
            return false;
        }

        return $group->users()->detach($userId) > 0;
    }
}
