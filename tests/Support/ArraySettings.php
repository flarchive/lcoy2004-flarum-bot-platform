<?php

declare(strict_types=1);

namespace Lcoy\BotPlatform\Tests\Support;

use Flarum\Settings\SettingsRepositoryInterface;

/**
 * 内存版设置仓库：满足平台所有服务的只读/写入需求，无需数据库。
 */
final class ArraySettings implements SettingsRepositoryInterface
{
    /** @param array<string, mixed> $values */
    public function __construct(
        private array $values = [],
    ) {
    }

    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $keyLike): void
    {
        foreach (array_keys($this->values) as $key) {
            if (str_starts_with($key, $keyLike)) {
                unset($this->values[$key]);
            }
        }
    }
}
