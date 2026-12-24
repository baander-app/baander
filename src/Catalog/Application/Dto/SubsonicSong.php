<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A song with everything one entry of the Subsonic-compatible API says about it, apart from the
 * member's own stars and plays. A credit is an artist's public ID with the name credited.
 *
 * @phpstan-type Credit array{id: string, name: string}
 */
final readonly class SubsonicSong
{
    /**
     * @param list<Credit> $artists      the primary credits of the song
     * @param list<Credit> $albumArtists the primary credits of its album
     * @param list<string> $genres
     */
    public function __construct(
        public Uuid $id,
        public string $publicId,
        public string $title,
        public Uuid $albumId,
        public string $albumPublicId,
        public string $albumTitle,
        public bool $albumHasCover,
        public array $artists,
        public array $albumArtists,
        public array $genres,
        public ?int $track,
        public ?int $disc,
        public ?int $year,
        public int $size,
        public string $mimeType,
        public string $path,
        public float $length,
        public ?int $bitrate,
        public ?int $sampleRate,
        public ?int $channels,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
