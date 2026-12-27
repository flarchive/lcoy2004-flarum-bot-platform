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

use Lcoy\BotPlatform\Bot\BotAccount;
use Lcoy\BotPlatform\Bot\BotAccountService;
use Lcoy\BotPlatform\Bot\BotRegistrar;
use Lcoy\BotPlatform\Task\TaskTypeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 编排面板的全部写操作（单一入口 + action 字段）。
 *
 * 每个 action 只改自己那一小块状态（任务编排 / 启停 / 人格 / 增删），
 * 避免整表覆盖造成并发写丢失。所有入参都做白名单与存在性校验。
 *
 * 机器人账号的注册/注销经 BotRegistrar（与账号 API 同一防线：拒绝
 * 管理员、自动入组/退组）。
 *
 * 认证与 CSRF 由 admin 应用的中间件保证（RequireAdministrateAbility +
 * CheckCsrfToken），这里再 assertAdmin 一次作为纵深防御。
 */
class PanelActionController extends AdminController
{
    public function __construct(
        private readonly BotAccountService $bots,
        private readonly BotRegistrar $registrar,
        private readonly TaskTypeRegistry $registry,
    ) {
    }

    protected function handleAsAdmin(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $action = $body['action'] ?? null;

        if (! is_string($action) || ! in_array($action, ['add', 'remove', 'toggle', 'persona', 'priority', 'assign'], true)) {
            return Json::respond([
                'ok' => false,
                'error' => is_string($action) ? '未知操作：'.$action : '缺少有效的 action。',
            ], 422);
        }

        $userId = Input::positiveInt($body['userId'] ?? null);

        if ($userId === null) {
            return Json::respond(['ok' => false, 'error' => '缺少有效的 userId。'], 422);
        }

        return match ($action) {
            'add' => $this->add($userId),
            'remove' => $this->remove($userId),
            'toggle' => $this->toggle($userId, $body['isEnabled'] ?? null),
            'persona' => $this->persona($userId, $body['persona'] ?? ''),
            'priority' => $this->priority($userId, $body['priority'] ?? null),
            'assign' => $this->assign($userId, $body['tasks'] ?? []),
            default => Json::respond(['ok' => false, 'error' => '未知操作：'.$action], 422),
        };
    }

    private function add(int $userId): ResponseInterface
    {
        [$account, $error] = $this->registrar->register($userId);

        if ($account === null) {
            return Json::respond(['ok' => false, 'error' => $error], 422);
        }

        return Json::respond([
            'ok' => true,
            'account' => [
                'userId' => (int) $account->user_id,
                'username' => (string) ($account->user->username ?? ('#'.$account->user_id)),
                'isEnabled' => (bool) $account->is_enabled,
                'priority' => $account->weight(),
                'persona' => '',
                'tasks' => [],
            ],
        ]);
    }

    private function remove(int $userId): ResponseInterface
    {
        if ($error = $this->registrar->deregister($userId)) {
            return Json::respond(['ok' => false, 'error' => $error], 404);
        }

        return Json::respond(['ok' => true]);
    }

    private function toggle(int $userId, mixed $rawEnabled): ResponseInterface
    {
        $enabled = Input::bool($rawEnabled);

        if ($enabled === null) {
            return Json::respond(['ok' => false, 'error' => 'isEnabled 必须是布尔值（true/false）。'], 422);
        }

        $account = $this->bots->setEnabled($userId, $enabled);

        if ($account === null) {
            return Json::respond(['ok' => false, 'error' => '该机器人账号不存在。'], 404);
        }

        return Json::respond(['ok' => true, 'isEnabled' => (bool) $account->is_enabled]);
    }

    private function persona(int $userId, mixed $persona): ResponseInterface
    {
        if (! is_string($persona)) {
            return Json::respond(['ok' => false, 'error' => 'persona 必须是字符串。'], 422);
        }

        $account = $this->bots->setPersona($userId, $persona === '' ? null : $persona);

        if ($account === null) {
            return Json::respond(['ok' => false, 'error' => '该机器人账号不存在。'], 404);
        }

        return Json::respond(['ok' => true]);
    }

    private function priority(int $userId, mixed $rawPriority): ResponseInterface
    {
        $priority = Input::intInRange($rawPriority, BotAccount::WEIGHT_MIN, BotAccount::WEIGHT_MAX);

        if ($priority === null) {
            return Json::respond(['ok' => false, 'error' => sprintf('权重必须是 %d..%d 的整数。', BotAccount::WEIGHT_MIN, BotAccount::WEIGHT_MAX)], 422);
        }

        $account = $this->bots->setPriority($userId, $priority);

        if ($account === null) {
            return Json::respond(['ok' => false, 'error' => '该机器人账号不存在。'], 404);
        }

        return Json::respond(['ok' => true, 'priority' => $account->weight()]);
    }

    /**
     * 保存拖拽结果：tasks 为有序数组 [{key, config}]，顺序即启用顺序。
     */
    private function assign(int $userId, mixed $tasks): ResponseInterface
    {
        if (! is_array($tasks) || ($tasks !== [] && ! array_is_list($tasks))) {
            return Json::respond(['ok' => false, 'error' => 'tasks 必须是有序数组。'], 422);
        }

        $known = array_keys($this->registry->all());
        $seen = [];

        foreach ($tasks as $task) {
            $key = is_array($task) && is_string($task['key'] ?? null) ? $task['key'] : '';

            if ($key === '') {
                return Json::respond(['ok' => false, 'error' => '任务项缺少 key。'], 422);
            }

            // 白名单：只接受注册表里存在的任务 key，防止写入任意键。
            if (! in_array($key, $known, true)) {
                return Json::respond(['ok' => false, 'error' => sprintf('未知任务类型：%s', $key)], 422);
            }

            // 同一任务在同一机器人上只能出现一次（去重键依赖这一点）。
            if (isset($seen[$key])) {
                return Json::respond(['ok' => false, 'error' => sprintf('任务 %s 重复出现。', $key)], 422);
            }

            $seen[$key] = true;
        }

        $account = $this->bots->saveAssignments($userId, $tasks);

        if ($account === null) {
            return Json::respond(['ok' => false, 'error' => '该机器人账号不存在。'], 404);
        }

        return Json::respond(['ok' => true, 'tasks' => array_keys((array) $account->task_config)]);
    }
}
