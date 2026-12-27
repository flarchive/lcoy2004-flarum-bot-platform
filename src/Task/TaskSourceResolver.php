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

use Flarum\Extension\Extension;
use Flarum\Extension\ExtensionManager;
use Illuminate\Support\Collection;

/**
 * 任务来源解析：任务类型来自哪个扩展。
 *
 * 面板要回答管理员最关心的问题——「我刚装的扩展到底加载成功了吗」。
 * 做法是反查任务类的文件路径，从中提取 composer 包名（vendor/package），
 * 再到扩展管理器里找出对应的扩展标题。
 *
 * 纯只读、无副作用；解析失败时退化为短类名，界面不会因此报错。
 */
class TaskSourceResolver
{
    /** @var array<class-string, array{id: string|null, title: string}> 单次请求内缓存 */
    private array $cache = [];

    /** @var array<string, Extension>|null composer 包名 => 扩展（惰性构建，避免每次扫描全部扩展） */
    private ?array $byPackage = null;

    public function __construct(
        private readonly ExtensionManager $extensions,
    ) {
    }

    /**
     * @param class-string $class
     * @return array{id: string|null, title: string}
     *         id 为 Flarum 扩展 ID（解析失败为 null），title 供界面展示
     */
    public function resolve(string $class): array
    {
        if (isset($this->cache[$class])) {
            return $this->cache[$class];
        }

        $package = $this->packageName($class);
        $extension = $package === null ? null : $this->extensionByPackage($package);

        return $this->cache[$class] = [
            'id' => $extension?->getId(),
            'title' => $extension?->getTitle() ?? $this->shortName($class),
        ];
    }

    /**
     * 从类文件路径推断 composer 包名。
     *
     * 形如 `/…/vendor/lcoy/bot-platform/src/Task/NoopTask.php`
     * → `lcoy/bot-platform`。
     */
    private function packageName(string $class): ?string
    {
        if (! class_exists($class) && ! interface_exists($class)) {
            return null;
        }

        $file = (new \ReflectionClass($class))->getFileName();

        if ($file === false) {
            return null;
        }

        // 同时兼容 vendor/ 与扩展以 path repository 软链（符号链接）安装的情形。
        if (preg_match('~/vendor/([^/]+)/([^/]+)/~', $file, $m) !== 1) {
            return null;
        }

        return $m[1].'/'.$m[2];
    }

    private function extensionByPackage(string $package): ?Extension
    {
        if ($this->byPackage === null) {
            $this->byPackage = [];

            /** @var Collection<array-key, Extension> $extensions */
            $extensions = $this->extensions->getExtensions();

            foreach ($extensions as $extension) {
                // Extension::$name 是 composer 包名（如 lcoy/bot-platform）。
                $name = $extension->name ?? null;

                if ($name !== null) {
                    $this->byPackage[$name] = $extension;
                }
            }
        }

        return $this->byPackage[$package] ?? null;
    }

    private function shortName(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }
}
