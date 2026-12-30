<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use DateTimeImmutable;

final class AudiobookFileState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public Uuid $bookId,
        public readonly Uuid $libraryId,
        /** Null when another file took its path, and where its contents went is not known. */
        public ?string $path,
        /** For a file without a path the last one. */
        public string $relativePath,
        public string $hash,
        public int $size,
        public AudioFileContents $contents,
        /** Whether an administrator decided to which book the file belongs. */
        public bool $placed,
        /** Counted from 1 among the files of the book that play; null for one that does not. */
        public ?int $position,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
