<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookField;
use DateTimeImmutable;
use InvalidArgumentException;

/** One recording of a book. Its files are AudiobookFile rows, and members' positions belong to it. */
final class Audiobook
{
    private function __construct(private AudiobookState $state) {}

    public static function create(Uuid $libraryId, BookFacts $facts): self
    {
        $now = new DateTimeImmutable();

        return new self(new AudiobookState(
            id: new Uuid(),
            publicId: new PublicId(),
            libraryId: $libraryId,
            facts: self::titled($facts),
            described: new BookFacts(),
            lockedFields: [],
            length: 0,
            coverImageId: null,
            coverHash: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(AudiobookState $state): self
    {
        return new self($state);
    }

    /**
     * Takes what an import found, except in the fields that an administrator corrected.
     *
     * @param BookFacts $described what the files beside the audio say, as part of the facts
     *
     * @return bool whether the book changed
     */
    public function describe(BookFacts $facts, BookFacts $described, int $length): bool
    {
        $facts = $facts->replacedBy($this->state->facts, $this->state->lockedFields) |> self::titled(...);
        if ($facts == $this->state->facts && $described == $this->state->described && $length === $this->state->length) {
            return false;
        }
        $this->state->facts = $facts;
        $this->state->described = $described;
        $this->state->length = $length;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Corrects fields for good.
     *
     * @param BookFacts       $facts  the new values of the given fields
     * @param list<BookField> $fields
     */
    public function correct(BookFacts $facts, array $fields): void
    {
        $this->state->facts = $this->state->facts->replacedBy($facts, $fields) |> self::titled(...);
        $this->lock(...$fields);
    }

    /** Shows the picture that an import found in the files, or none. */
    public function showCover(?Uuid $imageId, ?string $hash): void
    {
        if ($this->isLocked(BookField::Cover)) {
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
        $this->lock(BookField::Cover);
    }

    public function isLocked(BookField $field): bool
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

    public function getFacts(): BookFacts
    {
        return $this->state->facts;
    }

    public function getDescribed(): BookFacts
    {
        return $this->state->described;
    }

    public function getLength(): int
    {
        return $this->state->length;
    }

    public function getCoverImageId(): ?Uuid
    {
        return $this->state->coverImageId;
    }

    public function getCoverHash(): ?string
    {
        return $this->state->coverHash;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getState(): AudiobookState
    {
        return $this->state;
    }

    private function lock(BookField ...$fields): void
    {
        $locked = [...$this->state->lockedFields, ...$fields];
        $this->state->lockedFields = array_filter(BookField::cases(), static fn (BookField $field): bool => in_array($field, $locked, true)) |> array_values(...);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    private static function titled(BookFacts $facts): BookFacts
    {
        return trim($facts->title ?? '') !== '' ? $facts : throw new InvalidArgumentException('A book needs a title.');
    }
}
