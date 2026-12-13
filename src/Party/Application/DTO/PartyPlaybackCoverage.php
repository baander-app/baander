<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** Whom a party's playback grant covers at one moment, and for which of its items. */
final readonly class PartyPlaybackCoverage
{
    /**
     * @param list<string> $memberIds the live, unbarred members
     * @param list<string> $itemIds   the current item and the items waiting in the queue whose media still exists
     */
    public function __construct(
        private array $memberIds,
        private array $itemIds,
    ) {
    }

    /** A party that has ended, or no longer exists, covers nobody. */
    public static function none(): self
    {
        return new self([], []);
    }

    public function covers(Uuid $userId, Uuid $itemId): bool
    {
        return in_array($userId->toString(), $this->memberIds, true)
            && in_array($itemId->toString(), $this->itemIds, true);
    }
}
