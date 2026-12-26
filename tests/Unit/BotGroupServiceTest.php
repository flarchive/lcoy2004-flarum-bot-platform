<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\Group\Group;
use Lcoy\BotPlatform\Bot\BotGroupService;
use Lcoy\BotPlatform\Tests\Support\ArraySettings;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;

/**
 * Bot 分组全自动：迁移/面板都会 ensure()，且必须幂等——
 * 重复调用不能建出第二个分组，也不能重复插入成员关系。
 */
final class BotGroupServiceTest extends DatabaseTestCase
{
    public function test_ensure_creates_hidden_group_and_records_setting(): void
    {
        $settings = new ArraySettings();
        $service = new BotGroupService($settings);

        $group = $service->ensure();

        self::assertSame('Bots', $group->name_singular);
        self::assertTrue((bool) $group->is_hidden);
        self::assertSame((string) $group->id, (string) $settings->get(BotGroupService::SETTING_KEY));

        // 只建一个分组。
        self::assertSame(1, Group::query()->where('name_singular', 'Bots')->count());
    }

    public function test_ensure_is_idempotent(): void
    {
        $settings = new ArraySettings();
        $service = new BotGroupService($settings);

        $first = $service->ensure();
        $second = $service->ensure();

        self::assertSame((int) $first->id, (int) $second->id);
        self::assertSame(1, Group::query()->count());
    }

    public function test_ensure_reuses_existing_same_named_hidden_group(): void
    {
        // 模拟“旧版本手动建过分组、但设置丢了”的升级场景。
        $existing = new Group();
        $existing->name_singular = 'Bots';
        $existing->name_plural = 'Bots';
        $existing->is_hidden = true;
        $existing->save();

        $settings = new ArraySettings();
        $group = (new BotGroupService($settings))->ensure();

        self::assertSame((int) $existing->id, (int) $group->id);
        self::assertSame(1, Group::query()->count());
        self::assertSame((string) $existing->id, (string) $settings->get(BotGroupService::SETTING_KEY));
    }

    public function test_add_user_is_idempotent(): void
    {
        $this->makeBot(7, true, null);

        $service = new BotGroupService(new ArraySettings());

        self::assertTrue($service->addUser(7), '首次加入应返回 true');
        self::assertFalse($service->addUser(7), '重复加入应返回 false');

        self::assertSame(1, $service->ensure()->users()->count());
    }

    public function test_remove_user_is_idempotent(): void
    {
        $this->makeBot(11, true, null);
        $service = new BotGroupService(new ArraySettings());

        $service->addUser(11);

        self::assertTrue($service->removeUser(11), '移除已加入的成员应返回 true');
        self::assertFalse($service->removeUser(11), '重复移除应返回 false');
        self::assertSame(0, $service->ensure()->users()->count());
    }

    public function test_remove_user_without_group_is_noop(): void
    {
        // 分组从未创建时不应因移除而建组。
        self::assertFalse((new BotGroupService(new ArraySettings()))->removeUser(12));
        self::assertSame(0, Group::query()->count());
    }

    public function test_add_user_auto_creates_group(): void
    {
        $this->makeBot(9, true, null);

        $service = new BotGroupService(new ArraySettings());
        $service->addUser(9);

        self::assertSame('Bots', Group::query()->value('name_singular'));
        self::assertSame(1, $service->ensure()->users()->count());
    }
}
