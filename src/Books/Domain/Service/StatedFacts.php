<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\BookFacts;
use App\Shared\Domain\Service\NameKey;
use Normalizer;

/** Makes facts of what the package of a book states, which anybody can have written. */
final readonly class StatedFacts
{
    /** What calibre writes for a book without an author, in the languages of the web app and its neighbours. */
    private const array NO_AUTHOR = ['unknown', 'ukendt', 'ukjent', 'okaend', 'unbekannt', 'inconnu'];

    private const int MAX_AUTHORS = 50;

    /** @param list<string> $authors */
    public static function of(
        ?string $title,
        array $authors,
        ?string $series,
        ?string $number,
        ?int $year,
        ?string $publisher,
        ?string $language,
        ?string $description,
    ): BookFacts {
        $series = self::line($series);

        return new BookFacts(
            title: self::line($title),
            authors: self::authors($authors),
            series: $series,
            number: $series === null ? null : self::number($number),
            year: $year !== null && $year >= 1000 && $year <= 9999 ? $year : null,
            publisher: self::line($publisher),
            language: self::language($language),
            description: self::prose($description),
        );
    }

    /** One line without control characters, or null when it has no visible character. */
    public static function line(?string $text): ?string
    {
        $line = (string) preg_replace('/[\s\p{Z}\p{Cc}]+/u', ' ', self::composed($text));
        $line = mb_trim(mb_substr($line, 0, BookFacts::LINE_LENGTH));

        return preg_match('/[^\p{Z}\p{C}]/u', $line) === 1 ? $line : null;
    }

    /** The number as a person writes it: calibre states `2.0` for the second book. Null for what is none. */
    private static function number(?string $number): ?string
    {
        $number = self::line($number);

        return match (true) {
            $number === null, mb_strlen($number) > 20 => null,
            preg_match('/^\d{1,6}(?:\.\d{1,3})?$/', $number) === 1 => (string) (float) $number,
            default => $number,
        };
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> each person once
     */
    private static function authors(array $names): array
    {
        $authors = [];
        foreach ($names as $name) {
            $name = self::line($name);
            $key = $name === null ? '' : NameKey::of($name);
            if ($name !== null && preg_match('/[\p{L}\p{N}]/u', $name) === 1 && !in_array($key, self::NO_AUTHOR, true)) {
                $authors[$key] ??= $name;
            }
        }

        return array_slice(array_values($authors), 0, self::MAX_AUTHORS);
    }

    private static function language(?string $tag): ?string
    {
        $tag = strtr(self::line($tag) ?? '', '_', '-');

        return preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,4}$/', $tag) === 1 && !in_array(strtolower($tag), ['und', 'mul', 'zxx'], true) ? $tag : null;
    }

    private static function prose(?string $text): ?string
    {
        $prose = str_replace(["\r\n", "\r"], "\n", self::composed($text))
            |> (static fn (string $text): string => (string) preg_replace(['/[^\P{Cc}\n\t]+/u', '/\n{3,}/'], ['', "\n\n"], $text))
            |> (static fn (string $text): string => mb_trim(mb_substr($text, 0, BookFacts::DESCRIPTION_LENGTH)));

        return $prose === '' ? null : $prose;
    }

    private static function composed(?string $text): string
    {
        return (string) Normalizer::normalize(mb_scrub($text ?? ''));
    }
}
