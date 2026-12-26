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
use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Bot\BotRegistrar;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 机器人账号管理：GET 列表 / POST 注册或更新。
 *
 * 权限：仅管理员（assertAdmin）。新注册经 BotRegistrar（与管理面板
 * 同一防线：拒绝管理员账号、自动加入 Bot 分组），更新则只覆盖传入
 * 的字段。管理员可启用/禁用账号（is_enabled）、编辑人格文本与每任务
 * 配置——满足“最小管理能力”要求。
 */
class AccountsController implements RequestHandlerInterface
{
    public function __construct(
        private readonly BotAccountService $bots,
        private readonly BotRegistrar $registrar,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        return strtolower($request->getMethod()) === 'post'
            ? $this->store($request)
            : $this->index();
    }

    private function index(): ResponseInterface
    {
        $rows = $this->bots->adminAccounts();

        $items = [];

        foreach ($rows as $row) {
            /** @var BotAccount $row */
            $items[] = [
                'id' => (int) $row->id,
                'userId' => (int) $row->user_id,
                'username' => (string) ($row->getAttribute('username') ?? ''),
                'isEnabled' => (bool) $row->is_enabled,
                'priority' => $row->weight(),
                'persona' => $row->persona,
                'taskConfig' => (array) ($row->task_config ?? []),
                'createdAt' => $row->created_at?->format('Y-m-d H:i:s'),
            ];
        }

        return Json::respond(['rows' => $items, 'total' => count($items)]);
    }

    private function store(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();

        $userId = Input::positiveInt($body['userId'] ?? null);

        if ($userId === null) {
            return Json::respond(['error' => '缺少有效的 userId。'], 422);
        }

        $existing = BotAccount::query()->where('user_id', $userId)->first();

        // 更新已有账号时只覆盖传入字段，省略的字段保持原值；新建用默认值。
        $isEnabled = $existing !== null ? (bool) $existing->is_enabled : true;

        if (array_key_exists('isEnabled', $body)) {
            // 严格解析布尔值："false" 字符串不能被 (bool) 当成 true。
            $parsedEnabled = Input::bool($body['isEnabled']);

            if ($parsedEnabled === null) {
                return Json::respond(['error' => 'isEnabled 必须是布尔值（true/false）。'], 422);
            }

            $isEnabled = $parsedEnabled;
        }

        // persona 允许字符串或 null；其他类型直接拒绝，避免静默清空原人格。
        if (array_key_exists('persona', $body)) {
            if ($body['persona'] !== null && ! is_string($body['persona'])) {
                return Json::respond(['error' => 'persona 必须是字符串或 null。'], 422);
            }

            $persona = $body['persona'];
        } else {
            $persona = $existing?->persona;
        }
        if (array_key_exists('taskConfig', $body)) {
            $taskConfig = $body['taskConfig'];

            // task_config 只接受「键 => 数组」结构（键存在即启用该任务）。
            if (! is_array($taskConfig)) {
                return Json::respond(['error' => 'taskConfig 必须是对象（任务 key => 配置数组）。'], 422);
            }

            foreach ($taskConfig as $key => $value) {
                if (! is_string($key) || ! is_array($value)) {
                    return Json::respond(['error' => 'taskConfig 的每个值都必须是数组（键为任务 key）。'], 422);
                }
            }
        } else {
            // 省略时保持原值；不重新校验库里已有数据，避免历史脏值卡住无关字段的更新。
            $taskConfig = $existing !== null ? (array) ($existing->task_config ?? []) : [];
        }

        $priority = null;

        // priority 可省略：新建默认 50，更新保持原值。
        if (array_key_exists('priority', $body) && $body['priority'] !== null) {
            $priority = Input::intInRange($body['priority'], BotAccount::WEIGHT_MIN, BotAccount::WEIGHT_MAX);

            if ($priority === null) {
                return Json::respond(['error' => sprintf('priority 必须是 %d..%d 的整数（越大越先执行）。', BotAccount::WEIGHT_MIN, BotAccount::WEIGHT_MAX)], 422);
            }
        }

        // 先完成全部入参校验再注册：避免后续校验失败时已留下半成品账号。
        // 新注册走 BotRegistrar：拒绝管理员账号、自动入组——与面板同一防线；
        // 初始字段直接随注册写入，不再「先注册再更新」二次写库。
        if ($existing === null) {
            [$account, $error] = $this->registrar->register(
                $userId,
                $isEnabled,
                is_string($persona) ? $persona : null,
                $taskConfig,
                $priority,
            );

            if ($account === null) {
                return Json::respond(['error' => $error], 422);
            }
        } else {
            // 直接复用上面已查出的记录，避免 upsert() 再按 user_id 查一次。
            $account = $this->bots->update(
                $existing,
                $isEnabled,
                is_string($persona) ? $persona : null,
                $taskConfig,
                $priority,
            );
        }

        return Json::respond([
            'id' => (int) $account->id,
            'userId' => (int) $account->user_id,
            'isEnabled' => (bool) $account->is_enabled,
            'priority' => $account->weight(),
        ]);
    }
}
