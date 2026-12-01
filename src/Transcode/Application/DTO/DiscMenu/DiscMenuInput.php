<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

/** One runtime command line queued by the session's owner, numbered in arrival order. */
final readonly class DiscMenuInput
{
    public function __construct(
        public int $sequence,
        public string $command,
    ) {
    }
}
