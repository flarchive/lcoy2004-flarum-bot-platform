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

namespace Lcoy\BotPlatform\Contracts;

use Flarum\User\User;

/**
 * 扩展动作契约：其他扩展实现本接口，把自己的能力注册成机器人可调用的动作。
 *
 * 与 BotTaskType（触发/编排）互补：任务描述“什么时候做什么”，
 * BotActionHandler 描述“一个可复用的论坛动作”，可被任意任务或扩展调用。
 *
 * 实现要求：
 *  - 动作名全局唯一，建议 `扩展id:资源.动作`（如 `blog:post.create`），
 *    1..100 字符；核心/平台保留 `core:`、`lcoy:`、`bot-platform:` 前缀；
 *  - handle() 内必须以传入的 $actor 身份执行（推荐注入 BotAction 走 JSON:API），
 *    不要绕过 Flarum 的 Gate/Policy 直接写库；
 *  - 返回 JSON 可序列化的数据（数组/标量/null），失败抛 BotActionFailed
 *    或任意异常（注册表统一归一）；
 *  - describe()['capabilities'] 声明无参能力名（如 `discussion.create`），
 *    平台会在调用前预检；需要资源参数的权限请在 handle() 内用 $actor->can() 判断。
 */
interface BotActionHandler
{
    /**
     * 全局唯一动作名（1..100 字符）。
     */
    public function name(): string;

    /**
     * 动作描述符，供管理目录展示与输入校验：
     *
     *  [
     *      'label'        => '创建文章',                      // 必填，面板展示名
     *      'description'  => '在博客扩展中创建一篇文章。',      // 可选
     *      'group'        => 'blog',                         // 可选，目录分组
     *      'capabilities' => ['blog.createPost'],             // 可选，无参能力预检
     *      'input'        => [                                // 可选，输入 schema
     *          'title' => ['type' => 'string', 'required' => true, 'default' => ''],
     *          'status' => ['type' => 'select', 'enum' => ['draft', 'published']],
     *          'pinned' => ['type' => 'boolean', 'default' => false],
     *          'views' => ['type' => 'integer', 'min' => 0, 'max' => 1000],
     *      ],
     *  ]
     *
     * input 支持的类型：string / text / integer / number / boolean / select / array；
     * 可选约束：required、default、enum、min、max。
     *
     * @return array<string, mixed>
     */
    public function describe(): array;

    /**
     * 以机器人身份执行动作。
     *
     * @param array<string, mixed> $input 已按 input schema 校验并填充 default 的参数
     * @return mixed JSON 可序列化结果（数组/标量/null）
     */
    public function handle(User $actor, array $input, ActionContext $context): mixed;
}
