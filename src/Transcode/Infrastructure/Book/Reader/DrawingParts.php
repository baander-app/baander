<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Dom\Document;
use Dom\Element;
use DOMException;
use SplObjectStorage;

/**
 * Finds the parts of drawings that would be repeated without end. A group that shows another one ten times,
 * which shows a third one ten times, makes a thousand million elements out of nine such lines, and the tab that
 * lays them out hangs. `use`, masks, clip paths, patterns and markers all repeat what they name, whether an
 * attribute or a style names it. A part that takes too much loses its id, so that nothing can name it.
 */
final class DrawingParts
{
    /** What one part may take, in elements. A large map or a page of formulas repeats some thousand. */
    private const int MAX_PART = 10_000;

    /** What all that is named in a document may take together. */
    private const int MAX_ALL = 100_000;

    /** What a browser needs beside the contents, in elements: a mask and a pattern have a picture of their own. */
    private const array PRICES = ['mask' => 10, 'pattern' => 10, 'clipPath' => 1];

    /** They are drawn once for each use, however much is in them. */
    private const array CHEAP = ['linearGradient', 'radialGradient', 'filter'];

    /** @var array<string, Element> the first element of each id */
    private array $parts = [];

    /** @var SplObjectStorage<Element, list<string>> the ids that an element names */
    private SplObjectStorage $named;

    /** @var array<string, int> what a part takes, up to a little more than it may */
    private array $costs = [];

    /** @var array<string, true> */
    private array $refused = [];

    /** @param list<array{selectors: list<string>, ids: list<string>}> $styled what the sheets of the document name, and for which elements */
    public function __construct(Document $document, array $styled)
    {
        $this->named = new SplObjectStorage();
        if ($document->getElementsByTagNameNS(CharacterCount::SVG, '*')->item(0) === null) {
            return;
        }
        foreach ($document->getElementsByTagNameNS('*', '*') as $element) {
            $id = $element->namespaceURI === CharacterCount::SVG ? SectionWriter::idOf($element) : '';
            if ($id !== '') {
                $this->parts[$id] ??= $element;
            }
            $this->name($element, self::namedIn($element));
            // An own property of the book is handed down to elements that name nothing.
            $isForAll = str_contains($element->getAttribute('style') ?? '', '--') && isset($this->named[$element]);
            $styled = $isForAll ? [...$styled, ['selectors' => ['*'], 'ids' => $this->named[$element]]] : $styled;
        }
        foreach ($styled as $rule) {
            foreach ($rule['selectors'] as $selector) {
                foreach (self::select($document, $selector) as $element) {
                    $this->name($element, $rule['ids']);
                }
            }
        }
        $this->refuse();
    }

    public function isRefused(string $id): bool
    {
        return isset($this->refused[$id]);
    }

    /** @param list<string> $ids */
    private function name(Element $element, array $ids): void
    {
        if ($ids !== []) {
            $this->named[$element] = [...($this->named[$element] ?? []), ...$ids];
        }
    }

    /** @return list<string> */
    private static function namedIn(Element $element): array
    {
        $ids = [];
        foreach ($element->attributes as $attribute) {
            if ($attribute->localName === 'href' || $attribute->localName === 'xlink:href') {
                $fragment = $element->localName === 'a' ? null : Address::of($attribute->value, '')->fragment;
                $ids = $fragment === null ? $ids : [...$ids, Markup::clean($fragment)];
            } elseif (str_contains($attribute->value, '(')) {
                $ids = [...$ids, ...StyleTokenizer::parts(StyleTokenizer::read($attribute->value))];
            }
        }

        return $ids;
    }

    /** @return iterable<Element> all of them for a selector that is not understood here */
    private static function select(Document $document, string $selector): iterable
    {
        try {
            return $document->querySelectorAll($selector);
        } catch (DOMException) {
            return $document->querySelectorAll('*');
        }
    }

    private function refuse(): void
    {
        $taken = [];
        foreach ($this->named as $element) {
            foreach ($this->named[$element] as $id) {
                $taken[$id] = ($taken[$id] ?? 0) + $this->costOf($id, $element);
            }
        }
        foreach ($this->costs as $id => $cost) {
            if ($cost > self::MAX_PART) {
                $this->refused[$id] = true;
                unset($taken[$id]);
            }
        }
        asort($taken);
        for ($all = array_sum($taken); $all > self::MAX_ALL && $taken !== []; $all -= array_pop($taken)) {
            $this->refused[(string) array_key_last($taken)] = true;
        }
    }

    private function costOf(string $id, Element $by): int
    {
        $part = $this->parts[$id] ?? null;
        if ($part === null || in_array($part->localName, self::CHEAP, true)) {
            return 0;
        }
        if (!isset($this->costs[$id])) {
            // Met again below itself it is a circle, which no drawing needs and browsers unroll in their own ways.
            $this->costs[$id] = self::MAX_PART + 1;
            $this->costs[$id] = min(self::MAX_PART + 1, $this->costIn($part) + (self::PRICES[$part->localName] ?? 0));
        }

        return $this->costs[$id] * ($part->localName === 'marker' ? self::cornersOf($by) : 1);
    }

    private function costIn(Element $element): int
    {
        $cost = 1;
        foreach ($this->named[$element] ?? [] as $id) {
            $cost += $this->costOf($id, $element);
        }
        for ($child = $element->firstElementChild; $child !== null && $cost <= self::MAX_PART; $child = $child->nextElementSibling) {
            $cost += $this->costIn($child);
        }

        return $cost;
    }

    /** A marker can stand at each corner of a line, which has two numbers at least for one. */
    private static function cornersOf(Element $line): int
    {
        return 2 + intdiv((int) preg_match_all('/\d+/', ($line->getAttribute('d') ?? '') . ($line->getAttribute('points') ?? '')), 2);
    }
}
