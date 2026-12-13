<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/** What an ended party played and skipped, as the members who took part read it after its end. */
final readonly class PartyRecap
{
    /**
     * @param list<PartyQueueItemView> $items the played and skipped items in queue order, each with what it showed when it was added
     */
    public function __construct(
        public PublicId $publicId,
        public PartyKind $kind,
        public DateTimeImmutable $endedAt,
        public array $items,
    ) {
    }
}
