<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use DateTimeImmutable;

final class PodcastEpisodeState
{
    /** @param list<EpisodeField> $lockedFields */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public Uuid $showId,
        public readonly Uuid $libraryId,
        /** Null when another file took its path, and where its contents went is not known. */
        public ?string $path,
        /** For a file without a path the last one. */
        public string $relativePath,
        public string $hash,
        public int $size,
        public AudioFileContents $contents,
        /** With a title and a date. */
        public EpisodeFacts $facts,
        /** What the files beside the episode say, as part of the facts. */
        public EpisodeFacts $described,
        public array $lockedFields,
        public ?Uuid $coverImageId,
        /** Digest of the picture beside the file, or else of the one in it, also while no image shows it yet. */
        public ?string $coverHash,
        /** Digest of the picture in the file. */
        public ?string $embeddedCoverHash,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
