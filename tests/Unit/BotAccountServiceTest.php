<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Unit;

use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Tests\Support\DatabaseTestCase;

/**
 * 拖拽编排的持久化：task_config 的键顺序就是管理员在面板里拖出来的顺序，
 * 刷新页面后必须保持一致（面板按 array_keys 渲染）。
 */
final class BotAccountServiceTest extends DatabaseTestCase
{
    public function test_assignments_keep_drag_order(): void
    {
        $this->makeBot(7, true, ['a' => [], 'b' => []]);

        $service = new BotAccountService();

        $account = $service->saveAssignments(7, [
            ['key' => 'b', 'config' => ['x' => 1]],
            ['key' => 'a'],
        ]);

        self::assertNotNull($account);
        self::assertSame(['b', 'a'], array_keys($account->task_config));
        self::assertSame(['x' => 1], $account->taskConfig('b'));
        self::assertSame([], $account->taskConfig('a'));

        // 重新读库（等价于刷新面板），顺序不变。
        $reloaded = BotAccount::query()->where('user_id', 7)->first();
        self::assertSame(['b', 'a'], array_keys($reloaded->task_config));
    }

    public function test_assignments_do_not_touch_enabled_or_persona(): void
    {
        $account = $this->makeBot(7, false, null);
        $account->persona = '保持我';
        $account->save();

        (new BotAccountService())->saveAssignments(7, [['key' => 'demo-noop']]);

        $reloaded = BotAccount::query()->where('user_id', 7)->first();
        self::assertFalse($reloaded->is_enabled, '拖拽编排不应改变启停状态');
        self::assertSame('保持我', $reloaded->persona, '拖拽编排不应覆盖人格文本');
    }

    public function test_empty_assignment_clears_config(): void
    {
        $this->makeBot(7, true, ['a' => [], 'b' => []]);

        $account = (new BotAccountService())->saveAssignments(7, []);

        self::assertNull($account->task_config);
        self::assertFalse($account->taskEnabled('a'));
    }

    public function test_malformed_entries_are_normalised(): void
    {
        $this->makeBot(7, true, null);

        $account = (new BotAccountService())->saveAssignments(7, [
            ['key' => 'a', 'config' => 'not-an-array'],   // 非数组配置 -> {}
            ['key' => ''],                                 // 空 key -> 丢弃
            'garbage',                                     // 非数组项 -> 丢弃
            ['config' => []],                              // 缺 key -> 丢弃
        ]);

        self::assertSame(['a'], array_keys((array) $account->task_config));
        self::assertSame([], $account->taskConfig('a'));
    }

    public function test_unknown_user_returns_null(): void
    {
        self::assertNull((new BotAccountService())->saveAssignments(999, [['key' => 'a']]));
    }

    public function test_priority_defaults_persists_and_normalises(): void
    {
        $service = new BotAccountService();

        $created = $service->upsert(8, true, null, null);
        self::assertSame(BotAccount::WEIGHT_DEFAULT, $created->weight());

        // 显式设置权重。
        $service->upsert(8, true, null, null, 90);
        self::assertSame(90, BotAccount::query()->where('user_id', 8)->first()->priority);

        // 更新时不传 priority 应保持原值，而不是重置为默认。
        $service->upsert(8, false, 'x', null);
        self::assertSame(90, BotAccount::query()->where('user_id', 8)->first()->priority);

        // 单独改权重 + 越界值收敛 + 不存在返回 null。
        self::assertSame(1, $service->setPriority(8, 1)?->weight());
        self::assertSame(100, $service->setPriority(8, 999)?->weight());
        self::assertSame(1, $service->setPriority(8, 0)?->weight(), '低于下限收敛到 1');
        self::assertNull($service->setPriority(999, 1));
    }

    public function test_resolve_actor_rejects_bot_promoted_to_admin(): void
    {
        $this->makeBot(9, true, null);

        $db = \Illuminate\Database\Eloquent\Model::resolveConnection();
        $db->table('groups')->insert([
            'id' => 1,
            'name_singular' => 'Admin',
            'name_plural' => 'Admins',
            'is_hidden' => false,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        $db->table('group_user')->insert(['user_id' => 9, 'group_id' => 1]);

        [$user, $error] = (new BotAccountService())->resolveActor(9);

        self::assertNull($user);
        self::assertStringContainsString('管理员', (string) $error);
    }

    public function test_is_bot_user_recognises_registered_accounts(): void
    {
        $this->makeBot(7, true, null);

        $service = new BotAccountService();

        self::assertTrue($service->isBotUser(7));
        self::assertFalse($service->isBotUser(999));
        self::assertFalse($service->isBotUser(0));
    }

    public function test_account_snapshots_are_flushed_after_writes(): void
    {
        $this->makeBot(7, true, ['a' => []]);

        $service = new BotAccountService();

        // 首次读取建立请求内快照。
        self::assertSame(['a'], array_keys((array) $service->allAccounts()->first()->task_config));

        // 编排保存后快照必须失效，否则同一请求后续逻辑会读到旧配置。
        $service->saveAssignments(7, [['key' => 'b']]);

        self::assertSame(['b'], array_keys((array) $service->allAccounts()->first()->task_config));
    }

    public function test_is_bot_user_snapshot_refreshes_after_writes_and_flush(): void
    {
        $service = new BotAccountService();

        self::assertFalse($service->isBotUser(9));

        // 通过服务注册新机器人后，ID 快照立即失效。
        $service->upsert(9, true, null, null);
        self::assertTrue($service->isBotUser(9));

        // 外部写入（如另一请求/任务）后，队列 Job 入口的 flush() 必须刷新。
        $this->makeBot(10, true, null);
        self::assertFalse($service->isBotUser(10));

        $service->flush();
        self::assertTrue($service->isBotUser(10));
    }
}
