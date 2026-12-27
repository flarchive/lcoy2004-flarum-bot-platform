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

use Carbon\Carbon;
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Run\DispatchResult;
use Lcoy\BotPlatform\Run\TriggerDispatcher;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * POST /api/bot-platform/run —— 手动触发一次任务实例。
 *
 * 存在的意义：扩展作者注册任务后不必等 cron 边界就能验证端到端链路。
 * 与调度触发完全同构：同样占用 dedupe_key、同样入队、同样在 worker 里
 * 做能力检查与执行，因此验证结果对 cron 场景有效。
 *
 * 去重键带时间戳与随机后缀：重复点击会各生成一次运行（便于连续调试），
 * 而不会与 cron / 事件实例互相吞掉。
 */
class ManualRunController extends AdminController
{
    public function __construct(
        private readonly TaskTypeRegistry $registry,
        private readonly BotAccountService $bots,
        private readonly TriggerDispatcher $dispatcher,
        private readonly ?LoggerInterface $log = null,
    ) {
    }

    protected function handleAsAdmin(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $rawTaskKey = $body['taskKey'] ?? null;

        if (! is_string($rawTaskKey) || $rawTaskKey === '') {
            return Json::respond(['ok' => false, 'error' => '缺少有效的 taskKey。'], 422);
        }

        $taskKey = $rawTaskKey;

        // userId 省略/0/空串表示全部订阅机器人；其余必须是正整数，
        // 避免 "12abc" 之类的脏输入被 (int) 静默转成 0 后误跑全部机器人。
        $rawUserId = $body['userId'] ?? null;
        $userId = 0;

        if ($rawUserId !== null && $rawUserId !== '' && $rawUserId !== 0 && $rawUserId !== '0') {
            $parsed = Input::positiveInt($rawUserId);

            if ($parsed === null) {
                return Json::respond(['ok' => false, 'error' => 'userId 必须是正整数。'], 422);
            }

            $userId = $parsed;
        }

        $type = $this->registry->get($taskKey);

        if ($type === null) {
            return Json::respond(['ok' => false, 'error' => sprintf('未知任务类型：%s', $taskKey)], 422);
        }

        $bots = $this->targets($taskKey, $userId);

        if ($bots === []) {
            return Json::respond([
                'ok' => false,
                'error' => $userId > 0
                    ? '该机器人不存在，或未启用此任务。'
                    : '没有任何启用的机器人订阅了此任务。',
            ], 422);
        }

        $occurrence = Carbon::now()->format('Y-m-d H:i:s');
        $queued = [];
        $skipped = [];
        $entries = [];
        $userIds = [];

        foreach ($bots as $bot) {
            $context = [
                'task_key' => $type->getKey(),
                'bot_user_id' => (int) $bot->user_id,
                'occurrence' => $occurrence,
                'trigger' => 'manual',
                'config' => $bot->taskConfig($type->getKey()),
                'persona' => $bot->persona,
            ];

            // 带随机后缀：手动触发是有意的重复执行，不应被上一轮的去重键挡住。
            $dedupeKey = implode('|', [
                $type->getKey(),
                (int) $bot->user_id,
                'manual',
                $occurrence,
                bin2hex(random_bytes(4)),
            ]);

            $entries[] = [
                'type' => $type,
                'bot' => $bot,
                'context' => $context,
                'dedupe_key' => $dedupeKey,
                'payload' => [
                    'trigger' => 'manual',
                    'occurrence' => $occurrence,
                ],
            ];
            $userIds[] = (int) $bot->user_id;
        }

        try {
            // 多个目标机器人合并排入一个统一 Drain Job，由 Drain 内部并发执行。
            $results = $this->dispatcher->enqueueBatch($entries);
        } catch (\Throwable $e) {
            // 不把内部异常细节（SQL、路径等）返回给客户端；管理员可在服务端日志排查。
            $this->log?->error('[bot-platform] 手动触发入队失败：'.$e->getMessage(), ['exception' => $e]);

            return Json::respond(['ok' => false, 'error' => '入队失败，请稍后重试或查看服务端日志。'], 500);
        }

        foreach ($results as $index => $result) {
            if ($result->queued()) {
                $queued[] = ['userId' => $userIds[$index], 'runId' => (int) $result->run->id];

                continue;
            }

            $skipped[] = [
                'userId' => $userIds[$index],
                'reason' => $result->status === DispatchResult::INVALID
                    ? (string) $result->reason
                    : '去重键冲突，请重试。',
            ];
        }

        if ($queued === []) {
            // 全部目标都被校验或去重拒绝：用 422 明确返回原因，
            // 面板/集成方才能显示“为什么没跑”，而不是一个模糊的 HTTP 200。
            return Json::respond([
                'ok' => false,
                'error' => (string) ($skipped[0]['reason'] ?? '没有可入队的运行。'),
                'queued' => [],
                'skipped' => $skipped,
            ], 422);
        }

        return Json::respond([
            'ok' => true,
            'queued' => $queued,
            'skipped' => $skipped,
        ]);
    }

    /**
     * 目标机器人：指定 userId 时只跑那一个；否则对全部订阅者跑。
     *
     * @return array<int, BotAccount>
     */
    private function targets(string $taskKey, int $userId): array
    {
        if ($userId > 0) {
            // 与「全部订阅者」路径同口径：账号启用且对应 user 仍存在。
            $account = $this->bots->enabledQuery()
                ->where(BotAccount::TABLE.'.user_id', $userId)
                ->first();

            return $account !== null && $account->taskEnabled($taskKey) ? [$account] : [];
        }

        return array_values(array_filter(
            $this->bots->enabledAccounts()->all(),
            static fn (BotAccount $bot): bool => $bot->taskEnabled($taskKey),
        ));
    }
}
