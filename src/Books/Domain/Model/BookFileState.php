<?php

declare(strict_types=1);

namespace App\Books\Domain\Model;

use App\Books\Domain\ValueObject\FileContents;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class BookFileState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public Uuid $bookId,
        public readonly Uuid $libraryId,
        public string $path,
        public string $relativePath,
        public string $hash,
        public int $size,
        /** Whether an administrator decided which book the file belongs to. */
        public bool $isPlaced,
        public FileContents $contents,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
