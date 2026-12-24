<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** An artist as the Subsonic-compatible API lists it, apart from the member's own star. */
final readonly class SubsonicArtist
{
    public function __construct(
        public Uuid $id,
        public string $publicId,
        public string $name,
        public bool $hasCover,
        public int $albumCount,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
