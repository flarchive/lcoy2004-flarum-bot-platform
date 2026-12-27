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

namespace Lcoy\BotPlatform\Admin;

/**
 * 编排面板静态资源清单：路径、MIME 与缓存版本号集中在唯一位置，
 * 避免 PanelController 与 PanelAssetController 各自维护一份文件名。
 */
final class PanelAssets
{
    public const CSS = 'css';

    public const JS = 'js';

    /** @var array<string, array{path: string, type: string}> */
    private const ASSETS = [
        self::CSS => [
            'path' => 'js/dist/panel.css',
            'type' => 'text/css; charset=utf-8',
        ],
        self::JS => [
            'path' => 'js/dist/panel.js',
            'type' => 'text/javascript; charset=utf-8',
        ],
    ];

    /**
     * 白名单键名解析为扩展内绝对路径；未知键名返回 null。
     */
    public static function path(string $name): ?string
    {
        $relative = self::ASSETS[$name]['path'] ?? null;

        return $relative === null ? null : dirname(__DIR__, 2).'/'.$relative;
    }

    public static function mime(string $name): ?string
    {
        return self::ASSETS[$name]['type'] ?? null;
    }

    /**
     * 以文件 mtime 作为缓存版本号；读取失败或缺失时退化为 1。
     */
    public static function version(string $name): int
    {
        $file = self::path($name);

        if ($file === null) {
            return 1;
        }

        $mtime = @filemtime($file);

        return $mtime === false || $mtime < 1 ? 1 : $mtime;
    }
}
