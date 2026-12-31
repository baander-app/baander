<?php

declare(strict_types=1);

namespace App\Books\Application\Command;

use App\Books\Application\Exception\InvalidBookCorrectionException;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookField;
use App\Shared\Domain\Service\GivenName;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * New values for some fields of a book. Null or an empty list empties a field; one left out stays. The number
 * belongs to the series, and both are corrected together.
 *
 * @phpstan-type Fields array{title?: ?string, authors?: list<string>|null, series?: ?string, seriesNumber?: ?string}
 */
#[Exclude]
final readonly class BookChange
{
    /** Of each text, in characters. */
    public const int MAX_LENGTH = BookFacts::LINE_LENGTH;

    /** @param Fields $fields */
    public function __construct(private array $fields)
    {
    }

    /** @return list<BookField> */
    public function changedFields(): array
    {
        $names = array_map(static fn (string $name): string => $name === 'seriesNumber' ? 'series' : $name, array_keys($this->fields));

        return array_map(BookField::from(...), array_unique($names)) |> array_values(...);
    }

    /** @throws InvalidBookCorrectionException when nothing is changed or a value is not possible */
    public function applyTo(BookFacts $current): BookFacts
    {
        if ($this->fields === []) {
            throw InvalidBookCorrectionException::because('nothing');
        }
        $series = $this->text('series', $current->series);
        $number = $this->text('seriesNumber', $current->number);

        return new BookFacts(
            title: $this->text('title', $current->title) ?? throw InvalidBookCorrectionException::because('title'),
            authors: array_key_exists('authors', $this->fields)
                ? array_map(self::filled(...), $this->fields['authors'] ?? []) |> array_filter(...) |> array_unique(...) |> array_values(...)
                : $current->authors,
            series: $series,
            number: match (true) {
                $series !== null => $number,
                ($this->fields['seriesNumber'] ?? null) !== null => throw InvalidBookCorrectionException::because('number'),
                // Without its series a number means nothing.
                default => null,
            },
            year: $current->year,
            publisher: $current->publisher,
            language: $current->language,
            description: $current->description,
        );
    }

    private function text(string $field, ?string $current): ?string
    {
        return array_key_exists($field, $this->fields) ? self::filled($this->fields[$field]) : $current;
    }

    /** Null for a text that is empty but for spaces. */
    private static function filled(?string $text): ?string
    {
        if (mb_trim($text ?? '') === '') {
            return null;
        }
        $name = GivenName::of((string) $text) ?? throw InvalidBookCorrectionException::because('text');

        return mb_strlen($name) <= self::MAX_LENGTH ? $name : throw InvalidBookCorrectionException::because('length');
    }
}
