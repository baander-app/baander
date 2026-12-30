<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use DateTimeImmutable;
use InvalidArgumentException;

/** An episode of a podcast, which is one audio file. */
final class PodcastEpisode implements StoredAudio
{
    use KeepsAudioFile;

    private function __construct(private PodcastEpisodeState $state) {}

    /** @param EpisodeFacts $facts with a title and a date */
    public static function create(
        Uuid $showId,
        Uuid $libraryId,
        string $path,
        string $relativePath,
        string $hash,
        int $size,
        AudioFileContents $contents,
        EpisodeFacts $facts,
    ): self {
        $now = new DateTimeImmutable();

        return new self(new PodcastEpisodeState(
            id: new Uuid(),
            publicId: new PublicId(),
            showId: $showId,
            libraryId: $libraryId,
            path: $path,
            relativePath: $relativePath,
            hash: $hash,
            size: $size,
            contents: $contents,
            facts: self::complete($facts),
            described: new EpisodeFacts(),
            lockedFields: [],
            coverImageId: null,
            coverHash: null,
            embeddedCoverHash: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(PodcastEpisodeState $state): self
    {
        return new self($state);
    }

    /** @return bool whether the episode changed */
    public function moveTo(Uuid $showId): bool
    {
        if ($showId->equals($this->state->showId)) {
            return false;
        }
        $this->state->showId = $showId;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Takes what an import found, except in the fields that an administrator corrected.
     *
     * @param EpisodeFacts $described what the files beside the episode say, as part of the facts
     *
     * @return bool whether the episode changed
     */
    public function describe(EpisodeFacts $facts, EpisodeFacts $described): bool
    {
        $facts = $facts->replacedBy($this->state->facts, $this->state->lockedFields) |> self::complete(...);
        if ($facts == $this->state->facts && $described == $this->state->described) {
            return false;
        }
        $this->state->facts = $facts;
        $this->state->described = $described;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Takes the digests of the pictures in the file and beside it, which comes first. No image shows a new one yet.
     *
     * @return bool whether the episode changed
     */
    public function carryPictures(?string $embedded, ?string $beside): bool
    {
        $shown = $beside ?? $embedded;
        if ($shown === $this->state->coverHash && $embedded === $this->state->embeddedCoverHash) {
            return false;
        }
        if ($shown !== $this->state->coverHash) {
            $this->state->coverImageId = null;
        }
        $this->state->coverHash = $shown;
        $this->state->embeddedCoverHash = $embedded;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Corrects fields for good.
     *
     * @param EpisodeFacts       $facts  the new values of the given fields
     * @param list<EpisodeField> $fields
     */
    public function correct(EpisodeFacts $facts, array $fields): void
    {
        $this->state->facts = $this->state->facts->replacedBy($facts, $fields) |> self::complete(...);
        $this->state->lockedFields = array_filter(
            EpisodeField::cases(),
            fn (EpisodeField $field): bool => in_array($field, [...$this->state->lockedFields, ...$fields], true),
        ) |> array_values(...);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getShowId(): Uuid
    {
        return $this->state->showId;
    }

    #[\Override]
    public function getOwnerId(): Uuid
    {
        return $this->state->showId;
    }

    public function getFacts(): EpisodeFacts
    {
        return $this->state->facts;
    }

    public function getDate(): EpisodeDate
    {
        return $this->state->facts->date ?? throw new InvalidArgumentException('An episode has a date.');
    }

    public function getCoverImageId(): ?Uuid
    {
        return $this->state->coverImageId;
    }

    public function getEmbeddedCoverHash(): ?string
    {
        return $this->state->embeddedCoverHash;
    }

    public function getState(): PodcastEpisodeState
    {
        return $this->state;
    }

    private static function complete(EpisodeFacts $facts): EpisodeFacts
    {
        return trim($facts->title ?? '') !== '' && $facts->date !== null ? $facts : throw new InvalidArgumentException('An episode needs a title and a date.');
    }
}
