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

use Flarum\Http\RequestUtil;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 管理控制器基类：统一在进入业务逻辑前校验管理员权限，收口请求体解析。
 *
 * 新增管理端点只需继承本类并实现 handleAsAdmin()，避免遗漏 assertAdmin。
 */
abstract class AdminController implements RequestHandlerInterface
{
    final public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        return $this->handleAsAdmin($request);
    }

    abstract protected function handleAsAdmin(ServerRequestInterface $request): ResponseInterface;

    /**
     * 解析 JSON/表单请求体；非数组（空体、标量等）一律视为空数组。
     *
     * @return array<string, mixed>
     */
    protected function body(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    /**
     * 读取路径参数：Flarum 的 ResolveRoute 把匹配结果放在 routeParameters 属性中，
     * RouteHandlerFactory 也会合并进 queryParams；优先读 routeParameters，兼容直调。
     */
    protected function routeParameter(ServerRequestInterface $request, string $name): mixed
    {
        $params = $request->getAttribute('routeParameters');

        if (is_array($params) && array_key_exists($name, $params)) {
            return $params[$name];
        }

        return $request->getQueryParams()[$name] ?? null;
    }
}
