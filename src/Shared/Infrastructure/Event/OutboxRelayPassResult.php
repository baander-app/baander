<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Event;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class OutboxRelayPassResult
{
    /**
     * @param bool $failed a batch failed; its records stay eligible for a later pass
     * @param bool $full a batch relayed as many records as it asked for, so more may be waiting
     */
    public function __construct(
        public bool $failed,
        public bool $full,
    ) {
    }
}
