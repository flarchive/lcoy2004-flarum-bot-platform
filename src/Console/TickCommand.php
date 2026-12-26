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

namespace Lcoy\BotPlatform\Console;

use Carbon\Carbon;
use Flarum\Console\AbstractCommand;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Run\RunManager;
use Lcoy\BotPlatform\Run\TriggerDispatcher;
use Lcoy\BotPlatform\Schedule\SchedulePlanner;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Symfony\Component\Console\Input\InputOption;

/**
 * 平台心跳：由 `php flarum schedule:run` 按设置频率驱动（也可手动执行）。
 *
 * 刻意保持轻薄——tick 里只允许做四件事：
 *   1. 清扫卡死的运行记录（与 tick 开关无关，始终执行，dry-run 除外）；
 *   2. 读取设置与注册表，短路无工作负载的情况；
 *   3. 用 SchedulePlanner 判断哪些 cron 实例落在本窗口；
 *   4. 经 TriggerDispatcher 原子占用 + 入队（不执行任何耗时操作）。
 * 一切执行（能力检查、命令派发）都发生在队列 worker 中。
 *
 * 手动调试：
 *   php flarum bot-platform:tick            # 正常入队
 *   php flarum bot-platform:tick --dry-run  # 只打印计划，不占用不入队
 */
class TickCommand extends AbstractCommand
{
    public const LAST_TICK_KEY = 'lcoy-bot-platform:last-tick';

    public function __construct(
        private readonly TaskTypeRegistry $registry,
        private readonly BotAccountService $bots,
        private readonly RunManager $runs,
        private readonly SchedulePlanner $planner,
        private readonly TriggerDispatcher $dispatcher,
        private readonly SettingsRepositoryInterface $settings,
        private readonly Repository $cache,
        private readonly ConfigRepository $config,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('bot-platform:tick')
            ->setDescription('机器人平台心跳：判断到期任务并入队（不执行）')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, '只打印将要入队的触发，不占用、不入队、不改变任何状态');
    }

    protected function fire(): int
    {
        $dryRun = (bool) $this->input->getOption('dry-run');
        $now = Carbon::now();

        // 清扫与注册表、tick 开关都无关，正常 tick 始终执行：worker 崩溃留下的
        // 卡死记录不应因为“没有 cron 任务”或“关闭了 cron 规划（事件/手动触发
        // 仍在用）”而永远无人回收。dry-run 必须保持只读。
        $staleMinutes = max(1, (int) $this->settings->get('lcoy-bot-platform.stale.minutes', 120));
        $swept = $dryRun ? 0 : $this->runs->sweepStale($staleMinutes, $now);

        // 总开关只关闭 cron 规划：不自愈以外的规划/占用/入队全部跳过。
        if (! (bool) $this->settings->get('lcoy-bot-platform.tick.enabled', true)) {
            return 0;
        }

        if ($this->registry->isEmpty() || $this->registry->scheduled() === []) {
            $this->rememberTick($now, $dryRun);

            return 0;
        }

        $bots = $this->bots->enabledAccounts()->all();

        if ($bots === []) {
            $this->rememberTick($now, $dryRun);

            return 0;
        }

        $lastTick = $this->lastTick($now);
        // CronExpression 只接受字符串时区。
        $timezone = (string) $this->config->get('app.timezone', 'UTC');
        $frequency = (string) $this->settings->get('lcoy-bot-platform.tick.frequency', 'minute');
        $graceMinutes = TickSchedule::FREQUENCY_MINUTES[$frequency] ?? 1;

        $planned = $this->planner->plan($this->registry, $bots, $lastTick, $now, $timezone, $graceMinutes);

        $enqueued = 0;
        $skipped = 0;
        $entries = [];

        foreach ($planned as $trigger) {
            $type = $trigger['type'];
            $bot = $trigger['bot'];
            $context = $trigger['context'];
            /** @var string|null $skipReason */
            $skipReason = $trigger['skip_reason'] ?? null;

            // 错过窗口的实例按默认策略跳过，不校验也不执行，直接记录原因。
            if ($skipReason === null) {
                // dry-run 也要能看到校验失败，与真实路径同一判定。
                // 扩展的 validateContext 抛错只跳过这一条，不打挂整个心跳。
                try {
                    $error = $type->validateContext($context);
                } catch (\Throwable $e) {
                    $this->comment(sprintf('跳过 %s：validateContext 异常：%s', $type->getKey(), $e->getMessage()));

                    continue;
                }

                if ($error !== null) {
                    $this->comment(sprintf('跳过 %s：%s', $type->getKey(), $error === '' ? '上下文校验未通过。' : $error));

                    continue;
                }
            }

            // cron 实例的天然身份：任务 + 机器人 + 到期时刻。同一实例
            // 无论被 tick 多少次，占用键都相同，由唯一索引兜底。
            $dedupeKey = implode('|', [$type->getKey(), (int) $bot->user_id, $trigger['occurrence']]);

            if ($dryRun) {
                if ($skipReason !== null) {
                    $this->comment(sprintf(
                        '[dry-run] 跳过 %s × 机器人#%d @ %s：%s',
                        $type->getKey(),
                        $bot->user_id,
                        $trigger['occurrence'],
                        $skipReason,
                    ));
                } else {
                    $this->info(sprintf('[dry-run] %s × 机器人#%d @ %s', $type->getKey(), $bot->user_id, $trigger['occurrence']));
                }

                continue;
            }

            $entries[] = [
                'type' => $type,
                'bot' => $bot,
                'context' => $context,
                'dedupe_key' => $dedupeKey,
                'payload' => ['trigger' => 'cron', 'occurrence' => $trigger['occurrence']],
                'skip_reason' => $skipReason,
            ];
        }

        if ($entries !== []) {
            // 本 tick 命中的所有机器人合并排入一个统一 Drain Job，内部并发执行。
            $results = $this->dispatcher->enqueueBatch($entries);

            foreach ($results as $result) {
                if ($result->queued()) {
                    $enqueued++;
                } elseif ($result->skipped()) {
                    $skipped++;
                }
            }
        }

        $this->rememberTick($now, $dryRun);

        $this->info(sprintf(
            'tick 完成：入队 %d 个任务实例%s，%s。上次 tick：%s。%s',
            $enqueued,
            $skipped > 0 ? sprintf('，按策略跳过 %d 条', $skipped) : '',
            $dryRun ? '跳过清扫' : ($swept > 0 ? sprintf('清扫 %d 条卡死记录', $swept) : '无需清扫'),
            $lastTick->format('Y-m-d H:i:s'),
            $dryRun ? '（dry-run：未占用、未入队、未清扫、未推进 last-tick）' : '',
        ));

        return 0;
    }

    /**
     * 上次 tick 时间。缓存丢失（首次运行/清缓存）时保守地假设上一
     * 分钟刚 tick 过：窗口只剩当下这一分钟，且唯一索引仍兜底去重。
     */
    private function lastTick(Carbon $now): Carbon
    {
        $stored = $this->cache->get(self::LAST_TICK_KEY);

        if ($stored instanceof \DateTimeInterface) {
            return Carbon::instance($stored);
        }

        if (is_string($stored) && $stored !== '') {
            try {
                return Carbon::parse($stored);
            } catch (\Throwable) {
                // 缓存值损坏：按首次运行处理，本次 tick 结束会覆写成正常值。
            }
        }

        return $now->copy()->subMinute();
    }

    /**
     * 记录本次 tick 时刻。--dry-run 不推进：调试不能吞掉应当执行的实例。
     */
    private function rememberTick(Carbon $now, bool $dryRun = false): void
    {
        if ($dryRun) {
            return;
        }

        // 永久缓存（不设 TTL）：值就是“最后一次 tick 时刻”，没有过期
        // 语义；缓存后端清掉它也不影响正确性（见 lastTick）。
        $this->cache->forever(self::LAST_TICK_KEY, $now->format('Y-m-d H:i:s'));
    }
}
