<?php

declare(strict_types=1);

namespace App\Activity\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class EpisodeAdvanceProgress
{
    public function __construct(
        public Uuid $memberId,
        public PublicId $sourceVideoPublicId,
        public PublicId $sourceEpisodePublicId,
        public PublicId $targetVideoPublicId,
        public PublicId $targetEpisodePublicId,
        public DateTimeImmutable $acknowledgedAt,
        public float $targetPositionSeconds,
        public ?float $sourceCompletionPositionSeconds = null,
    ) {}
}
