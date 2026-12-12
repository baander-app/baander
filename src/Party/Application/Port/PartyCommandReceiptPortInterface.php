<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * The request IDs of the party commands that were accepted, each with the revision it produced,
 * so a command sent again answers with that revision and changes nothing.
 */
interface PartyCommandReceiptPortInterface
{
    /** The revision the command with the request ID produced in the party; null when the party accepted no command with it. */
    public function revisionOf(Uuid $sessionId, Uuid $requestId): ?int;

    public function record(Uuid $sessionId, Uuid $requestId, int $revision, DateTimeImmutable $at): void;
}
