<?php

declare(strict_types=1);

namespace App\Playlist\Application\DTO;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A playlist as one member sees it: with their rights, and the count and length of the songs they can read. */
final readonly class MemberPlaylist
{
    /** @param float $length in seconds */
    public function __construct(
        public Uuid $id,
        public PublicId $publicId,
        public string $name,
        public ?string $description,
        public bool $isPublic,
        public bool $isOwn,
        public string $ownerName,
        public bool $mayChangeSongs,
        public int $songCount,
        public float $length,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
