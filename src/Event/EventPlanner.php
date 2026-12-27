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

namespace Lcoy\BotPlatform\Event;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Run\DispatchResult;
use Lcoy\BotPlatform\Run\TriggerDispatcher;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Psr\Log\LoggerInterface;

/**
 * 事件触发计划器：把一个领域事件转换为若干“待入队的任务实例”。
 *
 * 铁律——本类运行在 HTTP 请求进程里（事件监听器同步调用），因此：
 *   1. 只做轻量匹配并尽快入队（注册表查询 + 属性读取 + 占用 + push），
 *      能力检查与实际执行全部发生在队列 worker 的 BotDrainJob 里；
 *   2. 任何异常都不允许冒泡——机器人平台的故障绝不能把用户的发帖
 *      请求打挂。统一捕获、记日志、继续，dedupe 释放后下一事件可
 *      自然重新触发。
 *
 * 机器人账号只查一次库：全量载入后同时服务两件事——筛选「启用的
 * 机器人」作为触发目标，以及判定「事件发起者是否机器人」（防级联）。
 *
 * 平台内置监听器只订阅核心事件（Posted/Started）；其他扩展的自有
 * 事件只需在自己的 extend.php 里监听并调用本类的 dispatch()。
 */
class EventPlanner
{
    public function __construct(
        private readonly TaskTypeRegistry $registry,
        private readonly BotAccountService $bots,
        private readonly TriggerDispatcher $dispatcher,
        private readonly SettingsRepositoryInterface $settings,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * 派发一个领域事件：为每个订阅该事件且启用了对应任务的机器人
     * 生成一个任务实例并入队。任何异常都在此消化，绝不冒泡到用户请求。
     */
    public function dispatch(object $event): void
    {
        try {
            $this->planAndEnqueue($event);
        } catch (\Throwable $e) {
            $this->logSafely('error', sprintf(
                '[bot-platform] 事件触发处理失败（%s）：%s',
                $event::class,
                $e->getMessage(),
            ));
        }
    }

    private function planAndEnqueue(object $event): void
    {
        $eventClass = $event::class;

        $types = $this->registry->forEvent($eventClass);

        if ($types === []) {
            return;
        }

        $accounts = $this->bots->allAccounts();

        if ($accounts->isEmpty()) {
            return;
        }

        // 防级联：机器人账号自己触发的动作默认被忽略，避免任务互相
        // 触发形成机器人到机器人的风暴。行为由设置控制。
        if ($this->ignoreBotActors($event)) {
            return;
        }

        $bots = $accounts
            ->filter(static fn (BotAccount $bot): bool => $bot->is_enabled)
            ->values();

        if ($bots->isEmpty()) {
            return;
        }

        $entries = [];
        $meta = [];

        foreach ($types as $type) {
            // 先筛出启用了该任务的机器人：没人订阅就不必构建上下文。
            $subscribed = $bots
                ->filter(static fn (BotAccount $bot): bool => $bot->taskEnabled($type->getKey()))
                ->values();

            if ($subscribed->isEmpty()) {
                continue;
            }

            // buildContext 是任务类型自己的职责，只允许纯属性读取，
            // 禁止重量级查询（监听器必须秒级返回）。扩展实现抛错时
            // 只放弃该类型，不影响其他类型与用户请求。
            try {
                $context = $type->buildContext($event);
            } catch (\Throwable $e) {
                $this->logSafely('error', sprintf(
                    '[bot-platform] 任务 %s 的 buildContext 抛出异常：%s',
                    $type->getKey(),
                    $e->getMessage(),
                ));

                continue;
            }

            foreach ($subscribed as $bot) {
                try {
                    // 平台信封字段放在后面：buildContext 不得覆盖身份/配置/触发元数据。
                    $fullContext = array_merge($context, [
                        'trigger' => 'event',
                        'event' => $eventClass,
                        'task_key' => $type->getKey(),
                        'bot_user_id' => (int) $bot->user_id,
                        'config' => $bot->taskConfig($type->getKey()),
                        'persona' => $bot->persona,
                    ]);

                    $entries[] = [
                        'type' => $type,
                        'bot' => $bot,
                        'context' => $fullContext,
                        'dedupe_key' => $type->dedupeKey($fullContext),
                        'payload' => ['trigger' => 'event', 'event' => $eventClass],
                    ];
                    $meta[] = ['type' => $type->getKey(), 'userId' => (int) $bot->user_id];
                } catch (\Throwable $e) {
                    // dedupeKey 等任务级错误只放弃这一条，不影响其他机器人。
                    $this->logSafely('error', sprintf(
                        '[bot-platform] 事件触发 %s × 机器人 #%d 失败：%s',
                        $type->getKey(),
                        $bot->user_id,
                        $e->getMessage(),
                    ));
                }
            }
        }

        if ($entries === []) {
            return;
        }

        try {
            // 同一事件唤醒的所有机器人合并排入一个统一 Drain Job（内部并发执行）。
            $results = $this->dispatcher->enqueueBatch($entries);
        } catch (\Throwable $e) {
            // 入队失败等环境问题：记日志后返回，绝不冒泡到用户请求。
            // 占用已被 TriggerDispatcher 释放，下一事件可重新触发。
            $this->logSafely('error', sprintf(
                '[bot-platform] 事件触发入队失败：%s',
                $e->getMessage(),
            ));

            return;
        }

        foreach ($results as $index => $result) {
            if ($result->status === DispatchResult::INVALID) {
                // 校验失败：只记日志，不占用不入队。
                $this->logSafely('notice', sprintf(
                    '[bot-platform] 跳过任务 %s（机器人 #%d）：%s',
                    $meta[$index]['type'],
                    $meta[$index]['userId'],
                    $result->reason,
                ));
            }
        }
    }

    /**
     * 日志通道自身不可用（权限/磁盘/配置）时也不能影响调用方请求。
     */
    private function logSafely(string $level, string $message): void
    {
        try {
            $this->log->{$level}($message);
        } catch (\Throwable) {
        }
    }

    /**
     * 事件的发起者是否为机器人账号（设置
     * lcoy-bot-platform.events.ignore_bot_actors，默认开）。
     */
    private function ignoreBotActors(object $event): bool
    {
        if (! property_exists($event, 'actor')) {
            return false;
        }

        $actor = $event->actor ?? null;

        if (! $actor instanceof User) {
            return false;
        }

        if (! (bool) $this->settings->get('lcoy-bot-platform.events.ignore_bot_actors', true)) {
            return false;
        }

        // 复用 BotAccountService 请求内快照（O(1) 集合查询）。
        return $this->bots->isBotUser((int) $actor->id);
    }
}
