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

namespace Lcoy\BotPlatform\Run;

use Carbon\Carbon;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;

/**
 * 运行统计快照：管理面板与统计 API 共用同一份计算。
 *
 * 三个时间窗合并为**一次** GROUP BY 查询（条件求和），不再分别扫三遍；
 * 管理面板已查过机器人账号时可把规模传入，避免重复查询。
 */
class RunStats
{
    /** @var array<int, string> 统计窗口在返回值中的键名 */
    private const WINDOWS = ['last24h', 'last7d', 'retained'];

    public function __construct(
        private readonly TaskTypeRegistry $registry,
        private readonly BotAccountService $bots,
    ) {
    }

    /**
     * @param array{total: int, enabled: int}|null $bots 已载入的机器人规模；null 时自行查询
     * @return array{
     *     tasks: int,
     *     bots: array{total: int, enabled: int},
     *     runs: array<string, array<string, int>>,
     *     successRate7d: float|null
     * }
     */
    public function snapshot(?array $bots = null): array
    {
        if ($bots === null) {
            $accounts = $this->bots->allAccounts();
            $bots = [
                'total' => $accounts->count(),
                'enabled' => $accounts->filter(static fn (BotAccount $bot): bool => $bot->is_enabled)->count(),
            ];
        }

        $runs = $this->windows();
        $last7d = $runs['last7d'];

        return [
            'tasks' => count($this->registry->all()),
            'bots' => $bots,
            // last24h / last7d 按创建时间滚动窗口；retained 是保留期内全量。
            'runs' => $runs,
            'successRate7d' => self::successRate($last7d),
        ];
    }

    /**
     * 一次查询算出三个窗口的状态分布：
     *   - retained = 全部行按 status 汇总；
     *   - last24h / last7d = 条件求和。
     *
     * @return array<string, array<string, int>>
     */
    private function windows(): array
    {
        $now = Carbon::now();
        $dayAgo = $now->copy()->subDay();
        $weekAgo = $now->copy()->subDays(7);

        $rows = TaskRun::query()
            ->select('status')
            ->selectRaw('count(*) as n_total')
            // 单表聚合，用未限定列名：selectRaw 不做表前缀替换，带表名会在
            // 有表前缀的站点（如 flarum_）上报 Unknown column。
            ->selectRaw('sum(case when created_at >= ? then 1 else 0 end) as n_24h', [$dayAgo])
            ->selectRaw('sum(case when created_at >= ? then 1 else 0 end) as n_7d', [$weekAgo])
            ->groupBy('status')
            ->get();

        $empty = array_fill_keys(array_merge(['total'], TaskRun::STATUSES), 0);
        $windows = array_fill_keys(self::WINDOWS, $empty);

        foreach ($rows as $row) {
            $status = (string) $row->status;

            if (! isset($empty[$status])) {
                continue;
            }

            $counts = [
                'last24h' => (int) $row->n_24h,
                'last7d' => (int) $row->n_7d,
                'retained' => (int) $row->n_total,
            ];

            foreach ($counts as $window => $count) {
                $windows[$window][$status] = $count;
                $windows[$window]['total'] += $count;
            }
        }

        return $windows;
    }

    /**
     * 成功率只看已出结果的运行（success + failed），跳过/进行中不计入。
     *
     * @param array<string, int> $window
     */
    private static function successRate(array $window): ?float
    {
        $finished = $window[TaskRun::STATUS_SUCCESS] + $window[TaskRun::STATUS_FAILED];

        if ($finished === 0) {
            return null;
        }

        return round($window[TaskRun::STATUS_SUCCESS] * 100 / $finished, 1);
    }
}
