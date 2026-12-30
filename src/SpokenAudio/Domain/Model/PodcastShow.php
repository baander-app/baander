<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use DateTimeImmutable;
use InvalidArgumentException;

/** A podcast: the folder of its episodes. */
final class PodcastShow
{
    private function __construct(private PodcastShowState $state) {}

    /** @param ShowFacts $facts with a title */
    public static function create(Uuid $libraryId, string $folder, ShowFacts $facts): self
    {
        $now = new DateTimeImmutable();

        return new self(new PodcastShowState(
            id: new Uuid(),
            publicId: new PublicId(),
            libraryId: $libraryId,
            folder: $folder,
            facts: self::titled($facts),
            described: new ShowFacts(),
            lockedFields: [],
            orderedByNumber: false,
            coverImageId: null,
            coverHash: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(PodcastShowState $state): self
    {
        return new self($state);
    }

    /** @param ?string $folder null when another show took its folder, and its own episodes were not found yet */
    public function moveTo(?string $folder): void
    {
        $this->state->folder = $folder;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Takes what an import found, except in the fields that an administrator corrected.
     *
     * @param ShowFacts $described what the files in the folder say, as part of the facts
     *
     * @return bool whether the show changed
     */
    public function describe(ShowFacts $facts, ShowFacts $described, bool $orderedByNumber): bool
    {
        $facts = $facts->replacedBy($this->state->facts, $this->state->lockedFields) |> self::titled(...);
        if ($facts == $this->state->facts && $described == $this->state->described && $orderedByNumber === $this->state->orderedByNumber) {
            return false;
        }
        $this->state->facts = $facts;
        $this->state->described = $described;
        $this->state->orderedByNumber = $orderedByNumber;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Corrects fields for good.
     *
     * @param ShowFacts       $facts  the new values of the given fields
     * @param list<ShowField> $fields
     */
    public function correct(ShowFacts $facts, array $fields): void
    {
        $this->state->facts = $this->state->facts->replacedBy($facts, $fields) |> self::titled(...);
        $this->lock(...$fields);
    }

    /** Shows the picture that an import found, or none. */
    public function showCover(?Uuid $imageId, ?string $hash): void
    {
        if ($this->isLocked(ShowField::Cover)) {
            throw new InvalidArgumentException('An import does not replace a cover that was chosen.');
        }
        $this->state->coverImageId = $imageId;
        $this->state->coverHash = $hash;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Shows a picture that an administrator chose, for good. */
    public function chooseCover(Uuid $imageId): void
    {
        $this->state->coverImageId = $imageId;
        $this->state->coverHash = null;
        $this->lock(ShowField::Cover);
    }

    public function isLocked(ShowField $field): bool
    {
        return in_array($field, $this->state->lockedFields, true);
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getLibraryId(): Uuid
    {
        return $this->state->libraryId;
    }

    public function getFolder(): ?string
    {
        return $this->state->folder;
    }

    public function getFacts(): ShowFacts
    {
        return $this->state->facts;
    }

    public function getDescribed(): ShowFacts
    {
        return $this->state->described;
    }

    public function getCoverImageId(): ?Uuid
    {
        return $this->state->coverImageId;
    }

    public function getCoverHash(): ?string
    {
        return $this->state->coverHash;
    }

    public function getState(): PodcastShowState
    {
        return $this->state;
    }

    private function lock(ShowField ...$fields): void
    {
        $locked = [...$this->state->lockedFields, ...$fields];
        $this->state->lockedFields = array_filter(ShowField::cases(), static fn (ShowField $field): bool => in_array($field, $locked, true)) |> array_values(...);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    private static function titled(ShowFacts $facts): ShowFacts
    {
        return trim($facts->title ?? '') !== '' ? $facts : throw new InvalidArgumentException('A show needs a title.');
    }
}
