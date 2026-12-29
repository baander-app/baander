<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookField;
use DateTimeImmutable;

final class AudiobookState
{
    /** @param list<BookField> $lockedFields */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $libraryId,
        /** The title is never null here. */
        public BookFacts $facts,
        /** What the files beside the audio say; kept, because not every change of the book reads them again. */
        public BookFacts $described,
        public array $lockedFields,
        /** Of the files that play, in milliseconds. */
        public int $length,
        public ?Uuid $coverImageId,
        /** Digest of the picture that an import took from the files; null for none and for one that was chosen. */
        public ?string $coverHash,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
