<?php

declare(strict_types=1);

namespace App\Activity\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A member watching together with the one who plays the episode has reached its credits. */
final readonly class ReportEpisodeCreditsCommand
{
    public function __construct(
        public Uuid $memberId,
        public PublicId $videoPublicId,
        public PublicId $episodePublicId,
        public float $positionSeconds,
        public DateTimeImmutable $reportedAt,
    ) {}
}
