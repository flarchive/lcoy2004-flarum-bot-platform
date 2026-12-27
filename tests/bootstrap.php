<?php

declare(strict_types=1);

/*
 * 项目的 autoloader，无论扩展在自己的检出目录中（带有自己的
 * `vendor/`），还是作为包安装在论坛内部（`vendor/lcoy/bot-platform`
 * → `../../autoload.php`）。
 */

$candidates = [
    dirname(__DIR__).'/vendor/autoload.php',
    dirname(__DIR__).'/../../autoload.php',
];

foreach ($candidates as $autoload) {
    if (is_file($autoload)) {
        require $autoload;

        // 论坛运行在 UTC；否则 cron 窗口测试会继承机器 php.ini 时区。
        date_default_timezone_set('UTC');

        // 作为包安装时，扩展的 `autoload-dev` 不会进入论坛的
        // autoloader：测试的辅助类在这里加载。
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Lcoy\\BotPlatform\\Tests\\';

            if (! str_starts_with($class, $prefix)) {
                return;
            }

            $file = __DIR__.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';

            if (is_file($file)) {
                require $file;
            }
        });

        return;
    }
}

throw new RuntimeException('Composer autoloader not found. Run `composer install` first.');
