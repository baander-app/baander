<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application;

use Psr\Log\AbstractLogger;

/** Keeps what a party handler logs, for a test to read. */
final class PartyAuditLog extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> each record's level, message and context */
    public array $records = [];

    /** @param array<mixed> $context */
    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}
