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

use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /api/bot-platform/asset/{asset}：编排面板的静态样式/脚本。
 *
 * 面板 HTML 片段不再内联 2500+ 行 CSS/JS，改为独立资源并经管理员会话鉴权。
 * 放在 API 路由以避开 admin 中间件的 no-store 缓存覆盖；URL 带文件 mtime
 * 版本号，可安全使用 long-lived private 缓存。
 * 只允许白名单键名，文件路径完全由服务端固定，不接受任意路径。
 */
class PanelAssetController extends AdminController
{
    protected function handleAsAdmin(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->routeParameter($request, 'asset');
        $file = is_string($asset) ? PanelAssets::path($asset) : null;
        $mime = is_string($asset) ? PanelAssets::mime($asset) : null;

        if ($file === null || $mime === null) {
            return Json::respond(['error' => '未知面板资源。'], 404);
        }

        if (! is_file($file)) {
            return Json::respond(['error' => '面板资源文件不存在。'], 404);
        }

        $body = file_get_contents($file);

        if ($body === false) {
            return Json::respond(['error' => '无法读取面板资源。'], 500);
        }

        $response = new Response();
        $response->getBody()->write($body);

        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Cache-Control', 'private, max-age=31536000, immutable')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
