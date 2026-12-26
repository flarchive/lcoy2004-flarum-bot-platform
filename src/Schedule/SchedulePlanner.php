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

namespace Lcoy\BotPlatform\Schedule;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Cron\CronExpression;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Task\BotTaskType;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Psr\Log\LoggerInterface;

/**
 * cron 触发计划器（纯逻辑，可离线测试）。
 *
 * 判定规则：对每个 cron 任务类型 × 每个「启用了该任务」的机器人，找出
 * 落在 (lastTick, now] 窗口内的最后一次到期实例。窗口内更早的实例直接
 * 忽略，不会向队列倾倒积压。
 *
 * 传入 $graceMinutes 时额外判断「是否已错过」：距离到期超过一个 tick
 * 周期的实例会带上 skip_reason，由调用方记为 skipped 而不是执行（默认
 * 策略：错过窗口就跳过并记录原因，等待下一次正常到期）。
 *
 * @phpstan-type ScheduledTrigger array{
 *     type: BotTaskType,
 *     bot: BotAccount,
 *     occurrence: string,
 *     skip_reason: string|null,
 *     context: array<string, mixed>,
 * }
 */
class SchedulePlanner
{
    public function __construct(private readonly ?LoggerInterface $log = null)
    {
    }

    /**
     * @param array<BotAccount> $bots
     * @param string $timezone 时区名（如 "UTC"）：CronExpression 只接受字符串时区。
     * @param int|null $graceMinutes 允许的延迟（通常为 tick 周期分钟数）；
     *                               null 表示不判错过（兼容旧调用）。
     * @return ScheduledTrigger[]
     */
    public function plan(
        TaskTypeRegistry $registry,
        array $bots,
        CarbonInterface $lastTick,
        CarbonInterface $now,
        string $timezone,
        ?int $graceMinutes = null,
    ): array {
        if ($bots === []) {
            return [];
        }

        $triggers = [];

        foreach ($registry->scheduled() as $type) {
            // 先按机器人筛选再算 cron：任务没被任何机器人启用时，连
            // cron 解析都省掉。
            $subscribed = array_values(array_filter(
                $bots,
                static fn (BotAccount $bot): bool => $bot->taskEnabled($type->getKey()),
            ));

            if ($subscribed === []) {
                continue;
            }

            // 扩展写错 cron 表达式只跳过该任务，不让整个 tick（所有任务）每分钟崩一次。
            try {
                $cron = new CronExpression((string) $type->getSchedule());
                $occurrence = $this->latestOccurrence($cron, $lastTick, $now, $timezone);
            } catch (\Throwable $e) {
                $this->log?->warning(sprintf(
                    '[bot-platform] 任务类型 "%s" 的 cron 表达式无效，已跳过：%s',
                    $type->getKey(),
                    $e->getMessage(),
                ));

                continue;
            }

            if ($occurrence === null) {
                continue;
            }

            $skipReason = $graceMinutes === null
                ? null
                : $this->missedReason($occurrence, $now, $timezone, $graceMinutes);

            foreach ($subscribed as $bot) {
                $triggers[] = [
                    'type' => $type,
                    'bot' => $bot,
                    'occurrence' => $occurrence,
                    'skip_reason' => $skipReason,
                    'context' => $this->context($type, $bot, $occurrence),
                ];
            }
        }

        return $triggers;
    }

    /**
     * (lastTick, now] 内最后一次到期时刻（Y-m-d H:i）或 null。
     *
     * 直接取「不晚于 now 的最近一次实例」（getPreviousRunDate，含当分钟），
     * 它若严格晚于 lastTick 即窗口内最后一次到期，否则窗口内没有任何到期。
     * 停机一天后恢复也只算一次（O(1)），不会逐分钟推进循环。
     */
    private function latestOccurrence(
        CronExpression $cron,
        CarbonInterface $lastTick,
        CarbonInterface $now,
        string $timezone,
    ): ?string {
        $latest = $cron->getPreviousRunDate($now, 0, true, $timezone);

        // 返回的是 UTC/指定时区的 DateTime；格式化为分钟精度后与旧行为一致。
        return $latest > $lastTick ? $latest->format('Y-m-d H:i') : null;
    }

    /**
     * 到期实例是否已被错过（延迟超过一个 tick 周期）；错过时返回可读原因。
     */
    private function missedReason(
        string $occurrence,
        CarbonInterface $now,
        string $timezone,
        int $graceMinutes,
    ): ?string {
        $at = Carbon::parse($occurrence, $timezone);
        $lateSeconds = $now->copy()->setTimezone($timezone)->getTimestamp() - $at->getTimestamp();
        $graceSeconds = max(1, $graceMinutes) * 60;

        if ($lateSeconds <= $graceSeconds) {
            return null;
        }

        return sprintf(
            '错过定时窗口：应于 %s 执行，当前已延迟 %d 分钟，按默认策略跳过。',
            $occurrence,
            intdiv($lateSeconds, 60),
        );
    }

    /**
     * 组装 cron 触发的上下文（信封字段中的 run_id/dedupe_key 由
     * 调用方在占用后补上）。
     *
     * @return array<string, mixed>
     */
    private function context(BotTaskType $type, BotAccount $bot, string $occurrence): array
    {
        return [
            'task_key' => $type->getKey(),
            'bot_user_id' => (int) $bot->user_id,
            'occurrence' => $occurrence,
            'trigger' => 'cron',
            'config' => $bot->taskConfig($type->getKey()),
            'persona' => $bot->persona,
        ];
    }
}
