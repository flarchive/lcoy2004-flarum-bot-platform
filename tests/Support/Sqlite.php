<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Support;

use Illuminate\Database\SQLiteConnection;
use PDO;

/**
 * 每次测试都新建的内存 SQLite 连接：平台的 SQL 全部走 query builder
 * 写法（可移植），因此依赖唯一索引与状态流转的规则可以在没有
 * MariaDB 的情况下验证——绝不触碰站点生产数据库。
 */
final class Sqlite
{
    public static function connection(): SQLiteConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // 带名称：Eloquent 会把连接名写进已解析的模型。
        return new SQLiteConnection($pdo, ':memory:', '', ['name' => 'default']);
    }
}
