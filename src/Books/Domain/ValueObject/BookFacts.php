<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** What a file or its name says of a book, or what the book is; null or an empty list where nothing is said. */
final readonly class BookFacts
{
    /** The longest description, in characters. */
    public const int DESCRIPTION_LENGTH = 20_000;

    /** The longest of every other text; an index holds the titles, and an entry of it takes 2,704 bytes. */
    public const int LINE_LENGTH = 500;

    /**
     * @param list<string> $authors
     * @param ?string      $number      of the book in the series, such as `2` or `2.5`
     * @param ?string      $language    a language tag, such as `da` or `en-GB`
     * @param ?string      $description plain text with line breaks
     */
    public function __construct(
        public ?string $title = null,
        public array $authors = [],
        public ?string $series = null,
        public ?string $number = null,
        public ?int $year = null,
        public ?string $publisher = null,
        public ?string $language = null,
        public ?string $description = null,
    ) {
    }

    /** Takes from the next source what this one does not say. A number belongs to the series beside it. */
    public function completedFrom(self $next): self
    {
        return new self(
            title: $this->title ?? $next->title,
            authors: $this->authors ?: $next->authors,
            series: $this->series ?? $next->series,
            number: $this->series === null ? $next->number : $this->number,
            year: $this->year ?? $next->year,
            publisher: $this->publisher ?? $next->publisher,
            language: $this->language ?? $next->language,
            description: $this->description ?? $next->description,
        );
    }

    /** @param list<BookField> $fields the fields to take from the other facts, also when these say nothing there */
    public function replacedBy(self $other, array $fields): self
    {
        $values = [];
        foreach ($fields as $field) {
            $values += match ($field) {
                BookField::Title => ['title' => $other->title],
                BookField::Authors => ['authors' => $other->authors],
                BookField::Series => ['series' => $other->series, 'number' => $other->number],
            };
        }

        return clone($this, $values);
    }

    /** @return array<string, int|string|list<string>> without what is not said */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** @param array<string, mixed> $facts what toArray() gave */
    public static function fromArray(array $facts): self
    {
        return new self(...$facts);
    }
}
