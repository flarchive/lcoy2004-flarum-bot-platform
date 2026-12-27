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

/**
 * 管理端点共用的 JSON 响应。
 *
 * 刻意不用 JSON-API 格式：这些数据只服务于本扩展的管理操作，不参与
 * Flarum 的资源图（套上 data/relationships 包装只会让调用方多拆一层）。
 */
final class Json
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function respond(array $payload, int $status = 200): ResponseInterface
    {
        $body = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        $response = new Response();
        $response->getBody()->write($body === false ? '{}' : $body);

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            // 管理数据含账号配置与运行上下文，禁止任何中间缓存。
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withStatus($status);
    }
}
