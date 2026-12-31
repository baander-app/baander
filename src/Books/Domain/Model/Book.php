<?php

declare(strict_types=1);

namespace App\Books\Domain\Model;

use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookField;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/** A text that members read. Its files are BookFile rows, and members' places and marks belong to it. */
final class Book
{
    private function __construct(private BookState $state)
    {
    }

    public static function create(Uuid $libraryId, BookFacts $facts): self
    {
        $now = new DateTimeImmutable();

        return new self(new BookState(
            id: new Uuid(),
            publicId: new PublicId(),
            libraryId: $libraryId,
            facts: self::titled($facts),
            lockedFields: [],
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    public static function reconstitute(BookState $state): self
    {
        return new self($state);
    }

    /**
     * Takes what its files say, except in the fields that an administrator corrected.
     *
     * @return bool whether the book changed
     */
    public function describe(BookFacts $facts): bool
    {
        $facts = $facts->replacedBy($this->state->facts, $this->state->lockedFields) |> self::titled(...);
        if ($facts == $this->state->facts) {
            return false;
        }
        $this->state->facts = $facts;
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
        $locked = [...$this->state->lockedFields, ...$fields];
        $this->state->facts = $this->state->facts->replacedBy($facts, $fields) |> self::titled(...);
        $this->state->lockedFields = array_filter(BookField::cases(), static fn (BookField $field): bool => in_array($field, $locked, true)) |> array_values(...);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Whether an administrator decided what the book is called, by whom it is or where it belongs. */
    public function isCorrected(): bool
    {
        return $this->state->lockedFields !== [];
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

    public function getState(): BookState
    {
        return $this->state;
    }

    private static function titled(BookFacts $facts): BookFacts
    {
        return mb_trim($facts->title ?? '') !== '' ? $facts : throw new InvalidArgumentException('A book needs a title.');
    }
}
