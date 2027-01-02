<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Infrastructure\Doctrine\RequestWait;

final readonly class AsyncSleeper implements SleeperInterface
{
    public function __construct(private RequestWait $wait) {}

    public function sleep(float $seconds): void
    {
        $this->wait->begins();
        Async::sleep($seconds);
    }

    public function sleepThroughSignals(float $seconds): void
    {
        $this->wait->begins();
        Async::sleepThroughSignals($seconds);
    }
}
