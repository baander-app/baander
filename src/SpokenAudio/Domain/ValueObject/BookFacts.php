<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

use App\SpokenAudio\Domain\Service\WebAddress;

/** What a source says of a book; null or an empty list where it says nothing. */
final readonly class BookFacts
{
    /** The longest description, in characters. */
    public const int DESCRIPTION_LENGTH = 20_000;
    /** The longest of every other text; an index holds the titles, and an entry of it takes 2,704 bytes. */
    public const int LINE_LENGTH = 500;

    /**
     * @param list<string> $authors
     * @param list<string> $narrators
     * @param ?string      $place     in the series, such as `2` or `2.5`
     */
    public function __construct(
        public ?string $title = null,
        public ?string $subtitle = null,
        public array $authors = [],
        public array $narrators = [],
        public ?string $series = null,
        public ?string $place = null,
        public ?int $year = null,
        public ?string $publisher = null,
        public ?string $description = null,
        public ?string $asin = null,
        public ?string $isbn = null,
    ) {}

    /** Takes from the next source what this one does not say. A place belongs to the series beside it. */
    public function completedFrom(self $next): self
    {
        $sameSeries = $this->series === null || $next->series === null || mb_strtolower($this->series) === mb_strtolower($next->series);

        return new self(
            title: $this->title ?? $next->title,
            subtitle: $this->subtitle ?? $next->subtitle,
            authors: $this->authors ?: $next->authors,
            narrators: $this->narrators ?: $next->narrators,
            series: $this->series ?? $next->series,
            place: $this->place ?? ($sameSeries ? $next->place : null),
            year: $this->year ?? $next->year,
            publisher: $this->publisher ?? $next->publisher,
            description: $this->description ?? $next->description,
            asin: $this->asin ?? $next->asin,
            isbn: $this->isbn ?? $next->isbn,
        );
    }

    /** Leaves the address of a feed out of what members read. */
    public function withoutFeed(?string $feed): self
    {
        $line = static fn (?string $text): ?string => WebAddress::withoutFeed($text, $feed);

        return clone($this, [
            'title' => $line($this->title),
            'subtitle' => $line($this->subtitle),
            'publisher' => $line($this->publisher),
            'description' => $line($this->description),
        ]);
    }

    /** Shortens what a file says to the length that a book keeps. */
    public function cut(): self
    {
        $cut = [];
        foreach ($this->toArray() as $field => $value) {
            $length = $field === 'description' ? self::DESCRIPTION_LENGTH : self::LINE_LENGTH;
            $cut[$field] = match (true) {
                is_string($value) => mb_substr($value, 0, $length),
                is_array($value) => array_map(static fn (string $name): string => mb_substr($name, 0, $length), $value),
                default => $value,
            };
        }

        return self::fromArray($cut);
    }

    /** @param list<BookField> $fields the fields to take from the other facts, also when these say nothing there */
    public function replacedBy(self $other, array $fields): self
    {
        $values = [];
        foreach ($fields as $field) {
            $values += match ($field) {
                BookField::Title => ['title' => $other->title],
                BookField::Subtitle => ['subtitle' => $other->subtitle],
                BookField::Authors => ['authors' => $other->authors],
                BookField::Narrators => ['narrators' => $other->narrators],
                BookField::Series => ['series' => $other->series, 'place' => $other->place],
                BookField::Year => ['year' => $other->year],
                BookField::Publisher => ['publisher' => $other->publisher],
                BookField::Description => ['description' => $other->description],
                BookField::Cover => [],
            };
        }

        return clone($this, $values);
    }

    /** @return array<string, int|string|list<string>> without what the source does not say */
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
