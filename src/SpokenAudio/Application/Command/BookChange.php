<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookField;

/**
 * New values for some fields of a book. Null or an empty list empties a field; one left out stays. The
 * place stands in the series, and both are corrected together.
 *
 * @phpstan-type Fields array{
 *     title?: ?string, subtitle?: ?string, authors?: list<string>|null, narrators?: list<string>|null, series?: ?string,
 *     seriesPlace?: ?string, year?: ?int, publisher?: ?string, description?: ?string,
 * }
 */
final readonly class BookChange
{
    public const array FIELDS = ['title', 'subtitle', 'authors', 'narrators', 'series', 'seriesPlace', 'year', 'publisher', 'description'];

    /** @param Fields $fields */
    public function __construct(private array $fields) {}

    /** @return list<BookField> */
    public function changedFields(): array
    {
        $names = array_map(static fn (string $name): string => $name === 'seriesPlace' ? 'series' : $name, array_keys($this->fields));

        return array_map(BookField::from(...), array_unique($names)) |> array_values(...);
    }

    /** @throws InvalidBookCorrectionException when nothing is changed or a value is not possible */
    public function applyTo(BookFacts $current): BookFacts
    {
        if ($this->fields === []) {
            throw InvalidBookCorrectionException::because('nothing');
        }
        $facts = new BookFacts(
            title: $this->text('title', $current->title),
            subtitle: $this->text('subtitle', $current->subtitle),
            authors: $this->names('authors', $current->authors),
            narrators: $this->names('narrators', $current->narrators),
            series: $this->text('series', $current->series),
            place: $this->text('seriesPlace', $current->place),
            year: array_key_exists('year', $this->fields) ? $this->fields['year'] : $current->year,
            publisher: $this->text('publisher', $current->publisher),
            description: $this->text('description', $current->description),
            asin: $current->asin,
            isbn: $current->isbn,
        );

        return match (true) {
            $facts->title === null => throw InvalidBookCorrectionException::because('title'),
            $facts->cut() != $facts => throw InvalidBookCorrectionException::because('length'),
            $facts->year !== null && ($facts->year < 1000 || $facts->year > 9999) => throw InvalidBookCorrectionException::because('year'),
            $facts->series === null && ($this->fields['seriesPlace'] ?? null) !== null => throw InvalidBookCorrectionException::because('place'),
            // Without its series a place means nothing.
            $facts->series === null => $facts->replacedBy(new BookFacts(), [BookField::Series]),
            default => $facts,
        };
    }

    private function text(string $field, ?string $current): ?string
    {
        return array_key_exists($field, $this->fields) ? self::filled($this->fields[$field]) : $current;
    }

    /**
     * @param list<string> $current
     *
     * @return list<string>
     */
    private function names(string $field, array $current): array
    {
        return !array_key_exists($field, $this->fields)
            ? $current
            : array_map(self::filled(...), $this->fields[$field] ?? [])
                |> (static fn (array $names): array => array_filter($names, is_string(...)))
                |> array_unique(...)
                |> array_values(...);
    }

    private static function filled(?string $text): ?string
    {
        $text = mb_trim($text ?? '');

        return $text === '' ? null : $text;
    }
}
