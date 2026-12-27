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

namespace Lcoy\BotPlatform\Action;

use Closure;
use Flarum\User\User;
use Lcoy\BotPlatform\Capability\CapabilityDenied;
use Lcoy\BotPlatform\Contracts\ActionContext;
use Lcoy\BotPlatform\Contracts\BotActionHandler;
use Lcoy\BotPlatform\Contracts\BotActionProvider;
use Psr\Log\LoggerInterface;

/**
 * 扩展动作注册表：收集各扩展通过 Extend\BotActions 注册的 BotActionHandler。
 *
 * 协调规则（主动适配的内置 Provider 与第三方扩展共用此注册表）：
 *  - 动作名全局唯一，建议 `扩展id:资源.动作`，1..100 字符；
 *  - 平台核心原语保留 core:/lcoy:/bot-platform: 前缀，仅内置 Provider 可注册；
 *  - 内置 Provider 以低优先级（0）注册（含对 tags:/likes:/byobu: 等第三方扩展的
 *    主动适配）；第三方/上游扩展默认优先级 100，可用更高优先级显式覆盖这些普通
 *    命名空间下的内置动作（记 warning）；同优先级重名直接抛 RuntimeException
 *    （fail-fast，不静默覆盖）；
 *  - 单个 Provider 构造/描述失败只跳过该 Provider（记 warning），不影响其他动作；
 *  - handle() 抛 BotActionFailed / CapabilityDenied 原样透传，其余异常包装为
 *    BotActionFailed，沿用任务重试与终态失败分类。
 */
class BotActionRegistry
{
    public const MAX_NAME_LENGTH = 100;

    /** 第三方扩展注册动作时的默认优先级（高于内置 Provider 的 0）。 */
    public const DEFAULT_PRIORITY = 100;

    /** 平台内置 Provider 保留的动作名前缀。 */
    public const RESERVED_PREFIXES = ['core:', 'lcoy:', 'bot-platform:'];

    /** @var array<int, array{class: string, priority: int, allowReserved: bool}> */
    private array $entries = [];

    /** @var array<string, BotActionHandler>|null 惰性构建；构建失败（如同名冲突）不缓存 */
    private ?array $handlers = null;

    /** @var array<string, array<string, mixed>> 成功读取的动作描述缓存（describe() 抛错时不缓存） */
    private array $describeCache = [];

    private readonly ActionInputValidator $validator;

    /**
     * @param array<int, array{class?: mixed, priority?: mixed, allowReserved?: mixed}|string> $entries
     * @param Closure(string): (BotActionHandler|BotActionProvider|mixed) $factory 从容器解析提供者实例
     */
    public function __construct(
        array $entries,
        private readonly Closure $factory,
        private readonly ?LoggerInterface $log = null,
        ?ActionInputValidator $validator = null,
    ) {
        $this->validator = $validator ?? new ActionInputValidator();

        foreach ($entries as $entry) {
            if (is_string($entry)) {
                $this->entries[] = [
                    'class' => $entry,
                    'priority' => self::DEFAULT_PRIORITY,
                    'allowReserved' => false,
                ];

                continue;
            }

            if (! is_array($entry) || ! isset($entry['class']) || ! is_string($entry['class'])) {
                continue;
            }

            $this->entries[] = [
                'class' => $entry['class'],
                'priority' => isset($entry['priority']) ? (int) $entry['priority'] : self::DEFAULT_PRIORITY,
                'allowReserved' => (bool) ($entry['allowReserved'] ?? false),
            ];
        }
    }

    /**
     * 全部已注册动作（名称 => Handler）。
     *
     * @return array<string, BotActionHandler>
     */
    public function all(): array
    {
        if ($this->handlers === null) {
            $this->handlers = $this->instantiate();
        }

        return $this->handlers;
    }

    public function get(string $name): ?BotActionHandler
    {
        return $this->all()[trim($name)] ?? null;
    }

    /**
     * 管理目录用的动作描述列表（含提供者类名，由调用方补充来源扩展）。
     *
     * @return array<int, array{name: string, label: string, description: string, group: string, capabilities: array<int, string>, input: array<string, mixed>, provider: string}>
     */
    public function descriptors(): array
    {
        $items = [];

        foreach ($this->all() as $name => $handler) {
            try {
                $meta = $this->descriptorFor($name, $handler);
            } catch (\Throwable $e) {
                $this->log?->warning(sprintf(
                    '[bot-platform] 读取动作 %s（%s）描述失败：%s',
                    $name,
                    $handler::class,
                    $e->getMessage()
                ));

                continue;
            }

            $items[] = $meta + ['provider' => $handler::class];
        }

        return $items;
    }

    /**
     * 读取并归一化动作描述（成功结果按动作名缓存；describe() 抛错时不缓存）。
     *
     * @return array{name: string, label: string, description: string, group: string, capabilities: array<int, string>, input: array<string, mixed>}
     */
    private function descriptorFor(string $name, BotActionHandler $handler): array
    {
        if (isset($this->describeCache[$name])) {
            return $this->describeCache[$name];
        }

        $describe = $handler->describe();
        $capabilities = [];

        foreach ((array) ($describe['capabilities'] ?? []) as $ability) {
            if (is_string($ability) && $ability !== '') {
                $capabilities[] = $ability;
            }
        }

        $label = $describe['label'] ?? null;

        return $this->describeCache[$name] = [
            'name' => $name,
            'label' => is_string($label) && $label !== '' ? $label : $name,
            'description' => is_string($describe['description'] ?? null) ? $describe['description'] : '',
            'group' => is_string($describe['group'] ?? null) ? $describe['group'] : '',
            'capabilities' => array_values(array_unique($capabilities)),
            'input' => is_array($describe['input'] ?? null) ? $describe['input'] : [],
        ];
    }

    /**
     * 以指定 actor 身份调用动作：校验动作名、输入 schema、无参能力后委托 handle()。
     *
     * @param array<string, mixed> $input
     */
    public function call(User $actor, string $name, array $input = [], ?ActionContext $context = null): mixed
    {
        $name = trim($name);
        $handler = $this->get($name);

        if ($handler === null) {
            throw new BotActionFailed(sprintf('未知机器人动作：%s', $name === '' ? '(空)' : $name));
        }

        $context ??= ActionContext::forActor($actor);
        $actorLabel = $this->actorLabel($actor);

        try {
            $meta = $this->descriptorFor($name, $handler);
        } catch (\Throwable $e) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」执行动作 %s 失败：读取动作描述异常（%s）',
                $actorLabel,
                $name,
                $e->getMessage()
            ), 0, $e);
        }

        $input = $this->validator->validate($name, $meta['input'], $input);

        foreach ($meta['capabilities'] as $ability) {
            if (! $actor->can($ability)) {
                throw new CapabilityDenied(sprintf(
                    '机器人「%s」无权执行动作 %s：缺少能力 %s。',
                    $actorLabel,
                    $name,
                    $ability
                ));
            }
        }

        try {
            return $handler->handle($actor, $input, $context);
        } catch (CapabilityDenied|BotActionFailed $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BotActionFailed(sprintf(
                '机器人「%s」执行动作 %s 失败：%s',
                $actorLabel,
                $name,
                $e->getMessage()
            ), 0, $e);
        }
    }

    /**
     * @return array<string, BotActionHandler>
     */
    private function instantiate(): array
    {
        /** @var array<string, array{handler: BotActionHandler, priority: int, class: string}> $winners */
        $winners = [];

        foreach ($this->entries as $entry) {
            $class = $entry['class'];

            try {
                $provided = ($this->factory)($class);
            } catch (\Throwable $e) {
                $this->log?->warning(sprintf(
                    '[bot-platform] 动作提供者 %s 初始化失败，已跳过：%s',
                    $class,
                    $e->getMessage()
                ));

                continue;
            }

            if ($provided instanceof BotActionProvider) {
                try {
                    $handlers = $provided->handlers();
                } catch (\Throwable $e) {
                    $this->log?->warning(sprintf(
                        '[bot-platform] 动作提供者 %s::handlers() 失败，已跳过：%s',
                        $class,
                        $e->getMessage()
                    ));

                    continue;
                }

                foreach ($handlers as $handler) {
                    if (! $handler instanceof BotActionHandler) {
                        $this->log?->warning(sprintf(
                            '[bot-platform] 动作提供者 %s 返回了非 %s 项，已跳过。',
                            $class,
                            BotActionHandler::class
                        ));

                        continue;
                    }

                    $this->registerHandler($handler, $entry['priority'], $entry['allowReserved'], $winners);
                }

                continue;
            }

            if (! $provided instanceof BotActionHandler) {
                $this->log?->warning(sprintf(
                    '[bot-platform] 动作提供者 %s 未实现 %s 或 %s，已跳过。',
                    $class,
                    BotActionHandler::class,
                    BotActionProvider::class
                ));

                continue;
            }

            $this->registerHandler($provided, $entry['priority'], $entry['allowReserved'], $winners);
        }

        $handlers = [];

        foreach ($winners as $name => $winner) {
            $handlers[$name] = $winner['handler'];
        }

        return $handlers;
    }

    /**
     * 校验单个动作名并按优先级登记（冲突策略的唯一实现处）。
     *
     * @param array<string, array{handler: BotActionHandler, priority: int, class: string}> $winners
     */
    private function registerHandler(BotActionHandler $handler, int $priority, bool $allowReserved, array &$winners): void
    {
        $class = $handler::class;

        try {
            $name = trim($handler->name());
        } catch (\Throwable $e) {
            $this->log?->warning(sprintf(
                '[bot-platform] 动作提供者 %s 读取动作名失败，已跳过：%s',
                $class,
                $e->getMessage()
            ));

            return;
        }

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            $this->log?->warning(sprintf(
                '[bot-platform] 动作提供者 %s 的动作名无效（需 1..%d 字符），已跳过。',
                $class,
                self::MAX_NAME_LENGTH
            ));

            return;
        }

        if (! $allowReserved && $this->usesReservedPrefix($name)) {
            $this->log?->warning(sprintf(
                '[bot-platform] 动作 %s（%s）使用了平台保留前缀，仅内置 Provider 可注册，已跳过。',
                $name,
                $class
            ));

            return;
        }

        if (isset($winners[$name])) {
            $existing = $winners[$name];

            if ($existing['priority'] === $priority) {
                throw new \RuntimeException(sprintf(
                    '[bot-platform] 动作名冲突："%s" 同时被 %s 与 %s 以相同优先级 %d 注册，请改用各自扩展前缀。',
                    $name,
                    $existing['class'],
                    $class,
                    $priority
                ));
            }

            if ($existing['priority'] > $priority) {
                $this->log?->info(sprintf(
                    '[bot-platform] 动作 %s 保留 %s（优先级 %d），忽略 %s（优先级 %d）。',
                    $name,
                    $existing['class'],
                    $existing['priority'],
                    $class,
                    $priority
                ));

                return;
            }

            $this->log?->warning(sprintf(
                '[bot-platform] 动作 %s 由 %s（优先级 %d）覆盖 %s（优先级 %d）。',
                $name,
                $class,
                $priority,
                $existing['class'],
                $existing['priority']
            ));
        }

        $winners[$name] = [
            'handler' => $handler,
            'priority' => $priority,
            'class' => $class,
        ];
    }

    private function usesReservedPrefix(string $name): bool
    {
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function actorLabel(User $actor): string
    {
        $username = $actor->username ?? null;

        return is_string($username) && $username !== '' ? $username : '#'.(string) $actor->id;
    }
}
