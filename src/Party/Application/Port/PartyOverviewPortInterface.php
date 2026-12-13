<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyOverview;
use App\Shared\Domain\Model\PublicId;

/**
 * Parties as a super admin oversees them. The reads take no lock and write nothing: the reader
 * does not join the party, and its members see no change.
 */
interface PartyOverviewPortInterface
{
    /** @return list<PartyOverview> every party that has not ended, the oldest first */
    public function running(): array;

    /** The party, running or ended; null when no party has the public ID. */
    public function find(PublicId $publicId): ?PartyOverview;
}
