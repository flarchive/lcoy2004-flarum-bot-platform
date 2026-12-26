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

namespace Lcoy\BotPlatform\Task;

use Flarum\User\User;
use Lcoy\BotPlatform\Job\BotTaskJob;

/**
 * 机器人任务类型契约——其他扩展实现本接口并通过
 * \Lcoy\BotPlatform\Extend\BotTaskTypes 注册进平台。
 *
 * 平台（调度 tick 与事件监听）只依赖 TaskTypeRegistry，绝不直接依赖
 * 任何具体任务实现；核心也不内置任何具体业务行为。
 *
 * 生命周期：
 *
 *   cron 触发   TickCommand → SchedulePlanner 生成 context（含 occurrence、config）
 *   事件触发    监听器     → buildContext($event) 提取标量 context
 *   入队前      validateContext($context) / dedupeKey($context) / RunManager::claim()
 *   执行中      CapabilityGuard 以机器人 actor 校验 getRequiredCapabilities()
 *              然后 execute($context, $actor) 完成实际动作
 *
 * 约束：
 *  - buildContext() 返回的数组必须只含标量/嵌套标量数组（会存入运行记录
 *    context 并在需要时传给子进程，绝不允许放模型对象）；
 *  - execute() 必须以传入的 $actor 走 Flarum 原生授权与 API，禁止
 *    绕过 Gate 直接写库。
 */
interface BotTaskType
{
    /**
     * 任务类型的全局唯一标识（字母数字与连字符，如 "demo-noop"）。
     * 它进入 dedupe key、运行记录与管理界面，启用后不建议修改。
     */
    public function getKey(): string;

    /**
     * 人类可读的显示名。
     */
    public function getLabel(): string;

    /**
     * 本任务以机器人账号执行所需的 Flarum 能力（ability）名列表，
     * 如 ['discussion.start', 'discussion.reply']。执行前 CapabilityGuard 会以
     * 机器人 actor 逐项调用 User::can()；任何一项被拒即任务失败，
     * 记录可读错误，不会绕过授权。
     *
     * @return string[]
     */
    public function getRequiredCapabilities(): array;

    /**
     * cron 调度表达式（如 "0 9 * * 1"）；纯事件驱动的任务返回 null。
     * 粒度不得细于 tick 频率（详见 README）。
     */
    public function getSchedule(): ?string;

    /**
     * 订阅的核心/扩展事件类名列表（如 [Flarum\Post\Event\Posted::class]）。
     * 平台自身只监听核心事件集；其他扩展的自有事件经
     * EventPlanner::dispatch() 传入，同样通过本方法匹配。
     *
     * @return array<class-string>
     */
    public function getEvents(): array;

    /**
     * 每机器人任务配置的字段描述（直接驱动后台面板的表单渲染与
     * 管理 API 的 configSchema 字段）。形如：
     *
     *   ['greeting' => ['type' => 'string', 'required' => true, 'default' => '']]
     *
     * @return array<string, array<string, mixed>>
     */
    public function getConfigSchema(): array;

    /**
     * 把触发上下文封装为队列 Job（历史兼容：统一 Drain 链路直接从运行
     * 记录重建上下文，不再调用本方法）。默认实现见 AbstractBotTaskType。
     */
    public function createJob(array $context): BotTaskJob;

    /**
     * 入队前的上下文校验：返回 null 表示通过，返回可读错误信息则放弃
     * 触发并记日志（不入队、不占用）。
     */
    public function validateContext(array $context): ?string;

    /**
     * 由事件对象提取标量上下文（事件驱动任务的必经路径）。
     * 禁止做重量级查询——监听器必须保持轻量。
     *
     * @return array<string, mixed> 只含标量与嵌套标量数组
     */
    public function buildContext(object $event): array;

    /**
     * 该触发实例的去重键（与 task_key 一起拼进唯一索引）。
     * 同一 dedupe_key 永不重复执行——cron 实例由平台按 occurrence
     * 生成；事件实例由任务类型决定语义边界（如“同一帖子只处理一次”）。
     */
    public function dedupeKey(array $context): string;

    /**
     * 传入某能力的授权参数（User::can 的第二参数，如目标 Discussion）。
     * 返回 null 表示该能力无需参数。默认实现见 AbstractBotTaskType。
     */
    public function capabilityArguments(string $ability, array $context): mixed;

    /**
     * 以机器人账号（$actor）实际执行任务。抛出异常即本次尝试失败，
     * 记录后可重试（最多 3 次尝试）；成功则正常返回。
     *
     * 执行必须走 Flarum 原生 API / Gate（以 $actor 为 actor），
     * 不得绕过授权直接写数据库。
     */
    public function execute(array $context, User $actor): void;
}
