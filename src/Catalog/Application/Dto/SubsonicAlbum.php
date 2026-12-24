<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * An album with everything one entry of the Subsonic-compatible API says about it, apart from the
 * member's own stars and plays.
 *
 * @phpstan-import-type Credit from SubsonicSong
 */
final readonly class SubsonicAlbum
{
    /**
     * @param list<Credit> $artists the primary credits
     * @param list<string> $genres  the genres of its songs, the most frequent first
     */
    public function __construct(
        public Uuid $id,
        public string $publicId,
        public string $title,
        public array $artists,
        public array $genres,
        public ?int $year,
        public bool $hasCover,
        public int $songCount,
        public float $length,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
