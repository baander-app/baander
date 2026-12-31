<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\SectionText;
use Generator;

/** Finds places of an earlier text of a book again, by the words around them. */
final readonly class PlaceFinder
{
    /** In characters. Fewer words stand in too many places. */
    private const int SHORTEST = 12;

    /** @param array<int, SectionText> $sections by their number */
    public function __construct(private BookLayout $layout, private array $sections)
    {
    }

    /** The place with the same words around it, or the old number, as far as the book has it. */
    public function place(Anchor $anchor): Place
    {
        return $this->nearest($anchor->before, $anchor->after, $anchor->place)
            ?? $this->nearest('', $anchor->after, $anchor->place)
            ?? $this->nearest($anchor->before, '', $anchor->place)
            ?? $this->layout->nearest($anchor->place);
    }

    /**
     * Where a passage stands now. One in which something was corrected lies between the words before and behind it.
     *
     * @return array{Place, string} its place and its text, the old number and the old text when it is gone
     */
    public function passage(Anchor $anchor, string $text): array
    {
        $same = $this->nearest($anchor->before, $text . $anchor->after, $anchor->place)
            ?? $this->nearest('', $text . $anchor->after, $anchor->place)
            ?? $this->nearest($anchor->before, $text, $anchor->place)
            ?? $this->nearest('', $text, $anchor->place);
        if ($same !== null) {
            return [$same, $text];
        }
        $start = $this->nearest($anchor->before, '', $anchor->place);
        $end = $start === null ? null : $this->nearest('', $anchor->after, $start);
        $length = $end?->section === $start?->section ? (int) $end?->character - (int) $start?->character : 0;

        return $start !== null && $length > 0 && $length <= 2 * mb_strlen($text) + Anchor::CONTEXT
            ? [$start, mb_substr($this->sections[$start->section]->text, $start->character, $length)]
            : [$this->layout->nearest($anchor->place), $text];
    }

    /** The place between the two texts that is nearest to the old one, in its section before any other. */
    private function nearest(string $before, string $after, Place $old): ?Place
    {
        $words = $before . $after;
        if (mb_strlen($words) < self::SHORTEST) {
            return null;
        }
        foreach ($this->sectionsAround($old->section) as $section) {
            $text = $this->sections[$section]->text;
            $found = strpos($text, $words);
            if ($found === false) {
                continue;
            }
            $expected = $section === $old->section ? strlen(mb_substr($text, 0, $old->character)) - strlen($before) : 0;
            for ($next = $found; $next !== false && abs($next - $expected) <= abs($found - $expected); $next = strpos($text, $words, $next + 1)) {
                $found = $next;
            }

            return new Place($section, mb_strlen(substr($text, 0, $found + strlen($before))));
        }

        return null;
    }

    /** @return Generator<int> the numbers of the sections, the nearest first */
    private function sectionsAround(int $section): Generator
    {
        $furthest = max($section, count($this->layout->sections));
        for ($distance = 0; $distance <= $furthest; ++$distance) {
            foreach ($distance === 0 ? [$section] : [$section - $distance, $section + $distance] as $number) {
                if (isset($this->sections[$number])) {
                    yield $number;
                }
            }
        }
    }
}
