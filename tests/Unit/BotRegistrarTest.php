<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Flarum\Group\Group;
use Flarum\User\User;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Bot\BotGroupService;
use Lcoy\BotPlatform\Bot\BotRegistrar;
use Lcoy\BotPlatform\Tests\Support\ArraySettings;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;

/**
 * 机器人注册/注销的统一防线：任何入口（面板或账号 API）都拒绝管理员、
 * 拒绝重复注册、注册即入组、注销即退组。
 */
final class BotRegistrarTest extends DatabaseTestCase
{
    private ArraySettings $settings;
    private BotRegistrar $registrar;
    private BotGroupService $groups;

    protected function setUp(): void
    {
        parent::setUp();

        // 预置 Flarum 核心分组（真实站点总是存在）：否则测试库自增会把
        // Bot 分组建成 id=1，撞上 Group::ADMINISTRATOR_ID。
        $connection = \Illuminate\Database\Eloquent\Model::resolveConnection();

        foreach ([Group::ADMINISTRATOR_ID, Group::GUEST_ID, Group::MEMBER_ID] as $id => $name) {
            $connection->table('groups')->insert([
                'id' => $id,
                'name_singular' => ['Admin', 'Guest', 'Members'][$id],
                'name_plural' => ['Admins', 'Guests', 'Members'][$id],
                'is_hidden' => false,
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ]);
        }

        $this->settings = new ArraySettings();
        $this->groups = new BotGroupService($this->settings);
        $this->registrar = new BotRegistrar(new BotAccountService(), $this->groups);
    }

    public function test_register_creates_enabled_account_and_joins_group(): void
    {
        $this->insertUser(42, 'helper-bot');

        [$account, $error] = $this->registrar->register(42);

        self::assertNull($error);
        self::assertNotNull($account);
        self::assertTrue((bool) $account->is_enabled);

        $stored = BotAccount::query()->where('user_id', 42)->first();
        self::assertNotNull($stored, '注册必须落库');

        self::assertSame(1, $this->groups->ensure()->users()->count(), '注册即自动加入 Bot 分组');
    }

    public function test_register_rejects_unknown_user(): void
    {
        [$account, $error] = $this->registrar->register(999);

        self::assertNull($account);
        self::assertSame('用户 #999 不存在。', $error);
    }

    public function test_register_rejects_admin_account(): void
    {
        $this->insertUser(1, 'root');
        $this->makeAdmin(1);

        [$account, $error] = $this->registrar->register(1);

        self::assertNull($account);
        self::assertSame('管理员账号不能注册为机器人（会绕过全部授权检查）。', $error);
        self::assertSame(0, BotAccount::query()->count());
    }

    public function test_register_rejects_duplicate(): void
    {
        $this->insertUser(42, 'helper-bot');
        $this->registrar->register(42);

        [$account, $error] = $this->registrar->register(42);

        self::assertNull($account);
        self::assertSame('用户 #42 已经是机器人账号。', $error);
        self::assertSame(1, BotAccount::query()->count());
    }

    public function test_deregister_removes_account_and_group_membership(): void
    {
        $this->insertUser(42, 'helper-bot');
        $this->registrar->register(42);

        self::assertNull($this->registrar->deregister(42));
        self::assertSame(0, BotAccount::query()->count());
        self::assertSame(0, $this->groups->ensure()->users()->count(), '注销必须退出 Bot 分组');
    }

    public function test_deregister_unknown_user_returns_readable_error(): void
    {
        $error = $this->registrar->deregister(77);

        self::assertSame('用户 #77 不是已注册的机器人账号。', $error);
    }

    public function test_register_accepts_required_policies_for_bot(): void
    {
        $this->insertUser(42, 'helper-bot');

        $accepted = [];
        $registrar = new BotRegistrar(
            new BotAccountService(),
            $this->groups,
            function (User $user) use (&$accepted): void {
                $accepted[] = $user->id;
            }
        );

        [$account, $error] = $registrar->register(42);

        self::assertNull($error);
        self::assertNotNull($account);
        self::assertSame([42], $accepted, '注册机器人时必须同步接受站点强制条款，否则 Bots 分组权限会被降权为访客');
    }

    /**
     * 插入一个还不是机器人的普通用户。
     */
    private function insertUser(int $userId, string $username): void
    {
        \Illuminate\Database\Eloquent\Model::resolveConnection()->table('users')->insert([
            'id' => $userId,
            'username' => $username,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    /**
     * 把用户加入管理员分组（Group::ADMINISTRATOR_ID = 1，setUp 已建好）。
     */
    private function makeAdmin(int $userId): void
    {
        \Illuminate\Database\Eloquent\Model::resolveConnection()->table('group_user')->insert([
            'user_id' => $userId,
            'group_id' => Group::ADMINISTRATOR_ID,
        ]);

        // isAdmin() 走 User 模型的 groups 关系：确认夹具真的把它变成管理员。
        self::assertTrue(User::find($userId)->isAdmin(), '夹具必须产生真正的管理员');
    }
}
