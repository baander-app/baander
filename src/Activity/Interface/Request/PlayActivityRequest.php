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
        'songId' => new OA\Schema(
            description: 'Public ID of the song being played',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            default: null,
        ),
        'albumId' => new OA\Schema(
            description: 'Public ID of the album',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            default: null,
        ),
        'artistId' => new OA\Schema(
            description: 'Public ID of the artist',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            default: null,
        ),
        'movieId' => new OA\Schema(
            description: 'Public ID of the movie',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            default: null,
        ),
        'platform' => new OA\Schema(
            description: 'Playback platform (e.g. web, mobile, desktop)',
            type: 'string',
            nullable: true,
            maxLength: PlayActivityRequest::LABEL_LENGTH,
            default: null,
        ),
        'player' => new OA\Schema(
            description: 'Player application name',
            type: 'string',
            nullable: true,
            maxLength: PlayActivityRequest::LABEL_LENGTH,
            default: null,
        ),
        'playedAt' => new OA\Schema(
            description: 'When the play began, with a timezone and at most six fractional digits, for a play that is reported later. Without it, or with a time in the future, the time of the request counts.',
            type: 'string',
            format: 'date-time',
            nullable: true,
            default: null,
        ),
        'playId' => new OA\Schema(
            description: 'An ID that the client makes for this play. A play sent again with the same ID, because its answer was lost, counts once.',
            type: 'string',
            format: 'uuid',
            nullable: true,
            default: null,
        ),
    ],
    component: 'PlayActivityRequest',
)]
final readonly class PlayActivityRequest
{
    /** The longest platform or player name stored with a play. */
    public const int LABEL_LENGTH = 64;

    public function __construct(
        public ?string $songId = null,
        public ?string $albumId = null,
        public ?string $artistId = null,
        public ?string $movieId = null,
        #[Assert\Length(max: self::LABEL_LENGTH)]
        public ?string $platform = null,
        #[Assert\Length(max: self::LABEL_LENGTH)]
        public ?string $player = null,
        public ?string $playedAt = null,
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Uuid]
        public ?string $playId = null,
    ) {
    }

    public function playedTime(): ?DateTimeImmutable
    {
        return $this->playedAt === null ? null : ReportTime::parse($this->playedAt, 'playedAt');
    }
}
