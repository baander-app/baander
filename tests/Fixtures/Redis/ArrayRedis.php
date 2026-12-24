<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Redis;

use Redis;
use RedisException;

/** Keeps string keys and hashes in memory; `unreachable` makes every command fail as a lost connection does. */
final class ArrayRedis extends Redis
{
    /** @var array<string, string> */
    public array $values = [];
    /** @var array<string, array<string, string>> */
    public array $hashes = [];
    public bool $unreachable = false;

    public function get(string $key): mixed
    {
        $this->assertReachable();

        return $this->values[$key] ?? false;
    }

    /** @param array<mixed>|int|null $options */
    public function set(string $key, mixed $value, mixed $options = null): bool
    {
        $this->assertReachable();
        $this->values[$key] = (string) $value;

        return true;
    }

    public function hSet(string $key, mixed ...$fields_and_vals): int
    {
        $this->assertReachable();
        [$field, $value] = $fields_and_vals;
        $added = !isset($this->hashes[$key][(string) $field]);
        $this->hashes[$key][(string) $field] = (string) $value;

        return (int) $added;
    }

    /** @return array<string, string> */
    public function hGetAll(string $key): array
    {
        $this->assertReachable();

        return $this->hashes[$key] ?? [];
    }

    public function ping(?string $message = null): string
    {
        $this->assertReachable();

        return 'PONG';
    }

    public function dbSize(): int
    {
        $this->assertReachable();

        return count($this->values) + count($this->hashes);
    }

    private function assertReachable(): void
    {
        if ($this->unreachable) {
            throw new RedisException('Connection refused');
        }
    }
}
