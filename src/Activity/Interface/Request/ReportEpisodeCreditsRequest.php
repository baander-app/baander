<?php

declare(strict_types=1);

namespace App\Activity\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'episodeId' => new OA\Schema(
            description: 'Public ID of the episode the video plays',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'positionSeconds' => new OA\Schema(
            description: 'Playback position when the player reached the credits. A position more than one second before the episode\'s credits is refused.',
            type: 'number',
            format: 'double',
            minimum: 0,
        ),
        'reportedAt' => new OA\Schema(
            description: 'Time the player reached the credits, with a timezone and at most six fractional digits. Future reports use server receipt time. Every write the report makes carries this time, so the same report sent again changes nothing.',
            type: 'string',
            format: 'date-time',
        ),
    ],
    required: ['episodeId', 'positionSeconds', 'reportedAt'],
    component: 'ReportEpisodeCreditsRequest',
)]
final readonly class ReportEpisodeCreditsRequest
{
    public function __construct(
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $episodeId,
        #[Assert\PositiveOrZero]
        public float $positionSeconds,
        #[Assert\NotBlank]
        public string $reportedAt,
    ) {}

    public function reportedTime(): DateTimeImmutable
    {
        return ReportTime::parse($this->reportedAt);
    }
}
