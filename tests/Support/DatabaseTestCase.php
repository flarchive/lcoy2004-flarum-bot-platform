<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Support;

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

/**
 * 需要数据库（内存 SQLite）的用例共用：把平台的模型挂到测试连接上。
 */
abstract class DatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = Sqlite::connection();

        $resolver = new ConnectionResolver(['default' => $connection]);
        $resolver->setDefaultConnection('default');
        Model::setConnectionResolver($resolver);
        Model::clearBootedModels();

        Schema::install($connection->getSchemaBuilder());

        // 时区固定 UTC：与 bootstrap.php 一致，cron 窗口断言稳定。
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Model::clearBootedModels();
        FakeTask::$executed = [];

        parent::tearDown();
    }

    /**
     * 建一个机器人账号（users 表先补一行）。
     */
    protected function makeBot(
        int $userId,
        bool $enabled = true,
        ?array $taskConfig = null,
        int $priority = \Lcoy\BotPlatform\Bot\BotAccount::WEIGHT_DEFAULT,
    ): \Lcoy\BotPlatform\Bot\BotAccount {
        $builder = Model::resolveConnection()->table('users');

        if (! $builder->where('id', $userId)->exists()) {
            $builder->insert(['id' => $userId, 'username' => 'bot'.$userId, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }

        $account = new \Lcoy\BotPlatform\Bot\BotAccount();
        $account->user_id = $userId;
        $account->is_enabled = $enabled;
        $account->priority = $priority;
        $account->task_config = $taskConfig;
        $account->save();

        return $account;
    }
}
