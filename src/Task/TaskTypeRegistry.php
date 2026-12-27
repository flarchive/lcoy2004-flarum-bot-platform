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

use Closure;
use Psr\Log\LoggerInterface;

/**
 * 任务类型注册表。
 *
 * 平台所有触发机制（调度 tick、事件监听）只通过本注册表发现任务，
 * 不依赖任何具体实现——外部扩展经 Extend\BotTaskTypes 注册的任务
 * 与内置任务完全同权。类名由服务提供者从容器绑定
 * 'lcoy.bot-platform.task-classes' 传入，实例惰性构造、单例缓存，
 * getKey() 冲突时立即抛错（启动期快速失败）；单个任务类型构造失败
 * （依赖缺失、构造抛错等）只跳过它自己并记日志，不拖垮其他任务。
 *
 * @phpstan-type Factory Closure(class-string<BotTaskType>): BotTaskType
 */
class TaskTypeRegistry
{
    /** task_key 列宽（varchar(100)）。 */
    public const MAX_KEY_LENGTH = 100;

    /** @var array<string, BotTaskType> key => 实例（按 getKey() 索引） */
    private array $instances = [];

    /** @var array<string, BotTaskType>|null cron 类型缓存（避免每次 tick 重复扫描全部类型） */
    private ?array $scheduledCache = null;

    /** @var array<string, array<string, BotTaskType>>|null eventClass => key => 实例（事件触发时 O(1) 命中） */
    private ?array $eventMapCache = null;

    /** @var array<int, array<string, mixed>>|null 已组装好的任务元数据缓存 */
    private ?array $descriptorsCache = null;

    /** 是否已完成一次实例化（全部类都失败时也置位，避免每次调用重复重试）。 */
    private bool $initialized = false;

    /** @var array<class-string<BotTaskType>> */
    private array $classes;

    /** @param array<class-string<BotTaskType>> $classes */
    public function __construct(
        array $classes,
        private readonly Closure $factory,
        private readonly ?LoggerInterface $log = null,
    ) {
        $this->classes = array_values(array_unique($classes));
    }

    /**
     * 注册表中的全部任务类型（构造一次后缓存）。
     *
     * @return BotTaskType[] key => BotTaskType
     */
    public function all(): array
    {
        if (! $this->initialized) {
            // 先写回再置位：实例化中途因 key 冲突抛错时不留下半成品缓存，
            // 下次调用仍能一致地抛错而不是静默返回缺失部分类型的注册表。
            $this->instances = $this->instantiate();
            $this->initialized = true;
        }

        return $this->instances;
    }

    /**
     * 只含 cron 触发（getSchedule() 非 null）的类型。
     *
     * @return BotTaskType[]
     */
    public function scheduled(): array
    {
        if ($this->scheduledCache !== null) {
            return $this->scheduledCache;
        }

        $scheduled = [];

        foreach ($this->all() as $key => $type) {
            try {
                if ($type->getSchedule() !== null) {
                    $scheduled[$key] = $type;
                }
            } catch (\Throwable) {
                // 单个扩展的 getSchedule() 抛错只跳过它自己，不打挂整个心跳。
            }
        }

        return $this->scheduledCache = $scheduled;
    }

    /**
     * 声明订阅指定事件类的类型集合。
     *
     * @param class-string $eventClass
     * @return BotTaskType[]
     */
    public function forEvent(string $eventClass): array
    {
        if ($this->eventMapCache === null) {
            $map = [];

            foreach ($this->all() as $key => $type) {
                try {
                    $events = $type->getEvents();
                } catch (\Throwable) {
                    // 单个扩展的 getEvents() 抛错不应挡住同事件的其他任务。
                    continue;
                }

                if (! is_array($events)) {
                    continue;
                }

                foreach ($events as $event) {
                    if (is_string($event) && $event !== '') {
                        $map[$event][$key] = $type;
                    }
                }
            }

            $this->eventMapCache = $map;
        }

        return $this->eventMapCache[$eventClass] ?? [];
    }

    /**
     * 全部任务类型的公共元数据（管理 API 与面板共用，避免两侧各写一份拼装与容错）。
     *
     * @return array<int, array{
     *     key: string,
     *     label: string,
     *     requiredCapabilities: array<int, string>,
     *     schedule: ?string,
     *     events: array<int, string>,
     *     configSchema: array<int, mixed>,
     *     provider: class-string<BotTaskType>
     * }>
     */
    public function descriptors(): array
    {
        if ($this->descriptorsCache !== null) {
            return $this->descriptorsCache;
        }

        $items = [];

        foreach ($this->all() as $key => $type) {
            try {
                $items[] = [
                    'key' => $key,
                    'label' => $type->getLabel(),
                    'requiredCapabilities' => $type->getRequiredCapabilities(),
                    'schedule' => $type->getSchedule(),
                    'events' => $type->getEvents(),
                    'configSchema' => $type->getConfigSchema(),
                    'provider' => $type::class,
                ];
            } catch (\Throwable) {
                // 单个任务类型的元数据方法抛错只跳过它，不让整个管理接口 500。
            }
        }

        return $this->descriptorsCache = $items;
    }

    public function get(string $key): ?BotTaskType
    {
        $this->all();

        return $this->instances[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /**
     * 是否至少有一个任务类型（tick 的快速短路条件）。
     */
    public function isEmpty(): bool
    {
        return $this->classes === [];
    }

    /**
     * @return array<string, BotTaskType>
     */
    private function instantiate(): array
    {
        $instances = [];

        foreach ($this->classes as $class) {
            try {
                $type = ($this->factory)($class);
                $key = $type->getKey();
            } catch (\Throwable $e) {
                // 单个扩展的任务类型构造失败（依赖缺失/构造抛错等）只跳过它自己。
                $this->log?->warning(sprintf(
                    '[bot-platform] 跳过无法构建的任务类型 %s：%s',
                    $class,
                    $e->getMessage(),
                ));

                continue;
            }

            // 数据库字段：task_key varchar(100)、dedupe_key varchar(190)（含前缀）。
            // key 过长/为空会让运行记录写入失败；契约违规的类型直接跳过。
            if ($key === '' || mb_strlen($key) > self::MAX_KEY_LENGTH) {
                $this->log?->warning(sprintf(
                    '[bot-platform] 跳过任务类型 %s：key 必须为 1..%d 个字符的非空字符串。',
                    $class,
                    self::MAX_KEY_LENGTH,
                ));

                continue;
            }

            if (isset($instances[$key])) {
                throw new \RuntimeException(sprintf(
                    '[bot-platform] 任务类型 key 冲突："%s" 同时被 %s 与 %s 注册。',
                    $key,
                    get_class($instances[$key]),
                    $class,
                ));
            }

            $instances[$key] = $type;
        }

        return $instances;
    }
}
