<?php

declare(strict_types=1);

namespace App\Activity\Application\Command;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A party played a video or a song to its end at the instant while these members followed it. */
final readonly class RecordPartyHistoryCommand
{
    /** @param list<Uuid> $memberIds */
    public function __construct(
        public array $memberIds,
        public ?Uuid $videoId,
        public ?Uuid $songId,
        public DateTimeImmutable $endedAt,
    ) {}
}
