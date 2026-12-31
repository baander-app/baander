<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class PublicationState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $libraryId,
        /** What file names have to say to belong to this title; a rename leaves it alone. */
        public readonly string $titleKey,
        public string $title,
        public bool $titleLocked,
        public bool $rightToLeft,
        public bool $directionLocked,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
