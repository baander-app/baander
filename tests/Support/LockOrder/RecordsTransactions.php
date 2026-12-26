<?php

declare(strict_types=1);

namespace App\Tests\Support\LockOrder;

use Symfony\Component\Filesystem\Filesystem;

/** Gives a test records of its own, apart from the lane's. Connections opened between the two calls write them. */
trait RecordsTransactions
{
    private string $transactions;
    private string|false $lane;

    private function startRecording(): void
    {
        $this->transactions = sys_get_temp_dir() . '/lock-orders-' . bin2hex(random_bytes(8));
        mkdir($this->transactions, 0700);
        $this->lane = getenv(LockOrderMiddleware::DIRECTORY);
        putenv(LockOrderMiddleware::DIRECTORY . '=' . $this->transactions);
    }

    private function stopRecording(): void
    {
        putenv(LockOrderMiddleware::DIRECTORY . ($this->lane === false ? '' : '=' . $this->lane));
        new Filesystem()->remove($this->transactions);
    }

    /** @return list<array{opener: string, statements: list<array{string, list<string>}>}> */
    private function records(): array
    {
        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_merge([], ...array_map(static fn (string $file): array => file($file, FILE_IGNORE_NEW_LINES) ?: [], LaneReport::records($this->transactions))),
        );
    }
}
