<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use DateTimeImmutable;

final class PodcastShowState
{
    /** @param list<ShowField> $lockedFields */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $libraryId,
        /** Below the library's folder, and above those of the seasons; null while another show has it. */
        public ?string $folder,
        /** With a title. */
        public ShowFacts $facts,
        /** What the files in the folder say, as part of the facts. */
        public ShowFacts $described,
        public array $lockedFields,
        public ?Uuid $coverImageId,
        /** Digest of the picture that the show took from its folder or its episodes; null for a chosen one. */
        public ?string $coverHash,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
