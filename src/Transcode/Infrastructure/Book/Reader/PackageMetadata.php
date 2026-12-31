<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\XMLDocument;

/** What a package says about its book, in the words of EPUB 2, EPUB 3 and calibre. */
final readonly class PackageMetadata
{
    /** Longer ones are cut: nobody shows them, and a file of 4 MiB can hold one of 4 MiB. */
    private const int MAX_TEXT = 1_000;
    private const int MAX_DESCRIPTION = 20_000;
    private const int MAX_AUTHORS = 100;
    private const int MAX_NAME = 300;

    /** Elements after which a description goes on in a new line. */
    private const string BLOCK_END = '~<br\b[^>]*>|</(?:p|div|li|h[1-6]|blockquote|tr)\s*>~i';

    /**
     * @param list<array{name: string, sort: ?string}> $authors
     * @param string|null                              $cover the id of the picture, as EPUB 2 names it
     * @param list<string>                             $identifiers all of them, the one of the package first
     */
    private function __construct(
        public ?string $title,
        public array $authors,
        public ?string $series,
        public ?string $number,
        public ?string $language,
        public ?int $year,
        public ?string $publisher,
        public ?string $description,
        public array $identifiers,
        public ?string $cover,
        public bool $isFixed,
    ) {
    }

    public static function read(XMLDocument $document): self
    {
        $metadata = $document->getElementsByTagNameNS('*', 'metadata')->item(0);
        /** @var array<string, list<Element>> $terms the elements by their name without capitals, which old books write in capitals */
        $terms = [];
        /** @var array<string, string> $named what EPUB 2 and calibre say */
        $named = [];
        /** @var array<string, array<string, string>> $refined by the id that they refine and the property; '' for the book */
        $refined = [];
        $collections = [];
        foreach ($metadata?->getElementsByTagNameNS('*', '*') ?? [] as $element) {
            $name = strtolower($element->localName);
            if ($name !== 'meta') {
                $terms[$name][] = $element;
                continue;
            }
            $property = trim($element->getAttribute('property') ?? '');
            $target = ltrim(trim($element->getAttribute('refines') ?? ''), '#');
            if ($property === 'belongs-to-collection' && $target === '') {
                $collections[] = $element;
            } elseif ($property === 'role') {
                // One person can have several.
                $refined[$target][$property] = trim(($refined[$target][$property] ?? '') . ' ' . self::text($element));
            } elseif ($property !== '') {
                $refined[$target][$property] ??= self::text($element);
            }
            $named[trim($element->getAttribute('name') ?? '')] ??= trim($element->getAttribute('content') ?? '');
        }
        [$series, $number] = self::series($collections, $refined) ?? [$named['calibre:series'] ?? null, $named['calibre:series_index'] ?? null];

        return new self(
            title: self::title($terms['title'] ?? [], $refined),
            authors: self::authors($terms['creator'] ?? [], $refined),
            series: self::cut($series),
            number: self::cut($series) === null ? null : self::number($number),
            language: self::cut(self::text($terms['language'][0] ?? null)),
            year: self::year($terms['date'] ?? []),
            publisher: self::cut(self::text($terms['publisher'][0] ?? null)),
            description: self::description($terms['description'][0] ?? null),
            identifiers: self::identifiers($terms['identifier'] ?? [], $document->documentElement?->getAttribute('unique-identifier')),
            cover: self::cut($named['cover'] ?? null),
            isFixed: ($refined['']['rendition:layout'] ?? null) === 'pre-paginated' || strtolower($named['fixed-layout'] ?? '') === 'true',
        );
    }

    /**
     * @param list<Element>                        $titles
     * @param array<string, array<string, string>> $refined
     */
    private static function title(array $titles, array $refined): ?string
    {
        $isMain = static fn(Element $title): bool => ($refined[$title->getAttribute('id') ?? '']['title-type'] ?? null) === 'main' && $title->getAttribute('id') !== null;
        $isTitle = static fn(Element $title): bool => self::text($title) !== '';

        return self::cut(self::text(array_find($titles, $isMain) ?? array_find($titles, $isTitle)));
    }

    /**
     * @param list<Element>                        $creators
     * @param array<string, array<string, string>> $refined
     *
     * @return list<array{name: string, sort: ?string}>
     */
    private static function authors(array $creators, array $refined): array
    {
        $authors = [];
        foreach (array_slice($creators, 0, self::MAX_AUTHORS) as $index => $creator) {
            $id = $creator->getAttribute('id');
            $refinements = $id === null ? [] : $refined[$id] ?? [];
            $role = strtolower($refinements['role'] ?? self::attribute($creator, 'role') ?? '');
            $name = self::cut(self::text($creator), self::MAX_NAME);
            if ($name !== null && ($role === '' || preg_match('/(?:^|\W)(?:aut|author)(?:$| )/D', $role) === 1)) {
                $order = (int) ($refinements['display-seq'] ?? 0);
                $sort = self::cut($refinements['file-as'] ?? self::attribute($creator, 'file-as'), self::MAX_NAME);
                $authors[] = [$order === 0 ? PHP_INT_MAX : $order, $index, ['name' => $name, 'sort' => $sort]];
            }
        }
        sort($authors);

        return array_column($authors, 2);
    }

    /**
     * The first collection that calls itself a series, or else the first that does not say what it is. A set
     * is none: publishers mean lists by it, such as the best novels of a newspaper.
     *
     * @param list<Element>                        $collections
     * @param array<string, array<string, string>> $refined
     *
     * @return array{string, ?string}|null
     */
    private static function series(array $collections, array $refined): ?array
    {
        $unknown = null;
        foreach ($collections as $collection) {
            $id = $collection->getAttribute('id');
            $refinements = $id === null ? [] : $refined[$id] ?? [];
            $type = $refinements['collection-type'] ?? '';
            $series = [self::text($collection), $refinements['group-position'] ?? null];
            if ($series[0] !== '' && $type === 'series') {
                return $series;
            }
            $unknown ??= $series[0] !== '' && $type === '' ? $series : null;
        }

        return $unknown;
    }

    /** calibre writes `2.0` for the second book. */
    private static function number(?string $number): ?string
    {
        $number = trim($number ?? '');

        return preg_match('/^\d{1,6}(?:\.\d{1,3})*$/D', $number) === 1 ? preg_replace('/^(\d+)\.0+$/', '$1', $number) : null;
    }

    /**
     * The year in which the edition appeared, or else the work. EPUB 2 also has dates of the file.
     *
     * @param list<Element> $dates
     */
    private static function year(array $dates): ?int
    {
        $years = [];
        foreach ($dates as $date) {
            $event = strtolower(self::attribute($date, 'event') ?? '');
            $rank = array_search($event, ['publication', 'ops-publication', '', 'original-publication', 'issued'], true);
            if ($rank !== false && preg_match('/(?<!\d)([0-2]\d{3})(?!\d)/', self::text($date), $match) === 1 && (int) $match[1] > 0) {
                $years[$rank] ??= (int) $match[1];
            }
        }
        ksort($years);

        return array_values($years)[0] ?? null;
    }

    /** Publishers write HTML into it, mostly as text. */
    private static function description(?Element $description): ?string
    {
        $text = mb_substr($description->textContent ?? '', 0, self::MAX_DESCRIPTION * 4, 'UTF-8');
        if (preg_match('~<[a-z/][^>]*>|&[a-z]+;~i', $text) === 1) {
            $lines = (string) preg_replace(self::BLOCK_END, "\u{2029}", $text);
            $text = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $lines, LIBXML_NOERROR, 'UTF-8')->body->textContent ?? '';
        }
        $paragraphs = array_map(
            static fn(string $line): string => trim((string) preg_replace('/\s+/u', ' ', $line)),
            preg_split('/\x{2029}|\n\s*\n/u', $text) ?: [],
        );

        $filled = array_filter($paragraphs, static fn(string $line): bool => $line !== '');

        return self::cut(implode("\n", $filled), self::MAX_DESCRIPTION);
    }

    /**
     * @param list<Element> $identifiers
     *
     * @return list<string>
     */
    private static function identifiers(array $identifiers, ?string $unique): array
    {
        $isUnique = static fn(Element $identifier): bool => $identifier->getAttribute('id') === $unique && $unique !== null;
        $ordered = [...array_filter($identifiers, $isUnique), ...$identifiers];
        $texts = array_map(static fn(Element $identifier): string => mb_substr(trim($identifier->textContent ?? ''), 0, self::MAX_TEXT, 'UTF-8'), $ordered);

        return array_filter($texts, static fn(string $text): bool => $text !== '') |> array_unique(...) |> array_values(...);
    }

    /** An attribute of EPUB 2, whose namespace books forget. */
    private static function attribute(Element $element, string $name): ?string
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->localName === $name) {
                return trim($attribute->value);
            }
        }

        return null;
    }

    private static function text(?Element $element): string
    {
        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $element->textContent ?? ''));
    }

    private static function cut(?string $text, int $length = self::MAX_TEXT): ?string
    {
        $text = trim(mb_substr($text ?? '', 0, $length, 'UTF-8'));

        return $text === '' ? null : $text;
    }
}
