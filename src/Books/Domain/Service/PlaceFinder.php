<?php

declare(strict_types=1);

namespace App\Books\Domain\Service;

use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\SectionText;
use Generator;

/** Finds places of an earlier text of a book again, by the words around them and by the share of the book before them. */
final readonly class PlaceFinder
{
    /** In characters. Fewer words stand in too many places. */
    private const int SHORTEST = 12;

    /** @var array<int, int> how many characters stand before each section, and before the end of the last one */
    private array $starts;

    /** @param array<int, SectionText> $sections by their number */
    public function __construct(private BookLayout $layout, private array $sections)
    {
        $starts = [1 => 0];
        foreach ($layout->sections as $index => $section) {
            $starts[] = $starts[$index + 1] + $section->length;
        }
        $this->starts = $starts;
    }

    /** The place with the same words around it, or the old number, as far as the book has it. */
    public function place(Anchor $anchor): Place
    {
        $near = mb_substr($anchor->after, 0, Anchor::CONTEXT);

        return $this->nearest($anchor, [
            [$anchor->before, $anchor->after],
            ['', $anchor->after],
            [$anchor->before, $near],
            ['', $near],
            [$anchor->before, ''],
        ]) ?? $this->layout->nearest($anchor->place);
    }

    /**
     * Where a passage stands now. One in which something was corrected lies between the words before and behind it.
     *
     * @return array{Place, string} its place and its text, the old number and the old text when it is gone
     */
    public function passage(Anchor $anchor, string $text): array
    {
        $near = mb_substr($anchor->after, 0, Anchor::CONTEXT);
        $same = $this->nearest($anchor, [
            [$anchor->before, $text . $anchor->after],
            ['', $text . $anchor->after],
            [$anchor->before, $text . $near],
            ['', $text . $near],
            [$anchor->before, $text],
            ['', $text],
        ]);
        if ($same !== null) {
            return [$same, $text];
        }
        $start = $this->nearest($anchor, [[$anchor->before, '']]);
        $end = null;
        if ($start !== null) {
            $behind = $this->layout->offset($start) + mb_strlen($text);
            $end = $this->nearestTo($behind, '', $anchor->after) ?? $this->nearestTo($behind, '', $near);
        }
        $length = $end?->section === $start?->section ? (int) $end?->character - (int) $start?->character : 0;

        return $start !== null && $length > 0 && $length <= 2 * mb_strlen($text) + Anchor::CONTEXT
            ? [$start, mb_substr($this->sections[$start->section]->text, $start->character, $length)]
            : [$this->layout->nearest($anchor->place), $text];
    }

    /**
     * The nearest place of the first pair that stands in the book.
     *
     * @param list<array{string, string}> $contexts what stands before and behind the place
     */
    private function nearest(Anchor $anchor, array $contexts): ?Place
    {
        $expected = $anchor->share === null
            ? $this->layout->offset($this->layout->nearest($anchor->place))
            : (int) round($anchor->share * array_last($this->starts));
        foreach ($contexts as [$before, $after]) {
            $place = $this->nearestTo($expected, $before, $after);
            if ($place !== null) {
                return $place;
            }
        }

        return null;
    }

    /** The place between the two texts that is nearest to the expected one. */
    private function nearestTo(int $expected, string $before, string $after): ?Place
    {
        $words = $before . $after;
        if (mb_strlen($words) < self::SHORTEST) {
            return null;
        }
        $nearest = null;
        $distance = PHP_INT_MAX;
        foreach ($this->sectionsAround($expected) as $number => $away) {
            if ($away >= $distance) {
                break;
            }
            $text = $this->sections[$number]->text;
            $found = strpos($text, $words);
            if ($found === false) {
                continue;
            }
            // In bytes, because the characters before each find would have to be counted anew.
            $characters = max(0, $expected - $this->starts[$number]);
            $inSection = strlen(mb_substr($text, 0, $characters)) - strlen($before);
            for ($next = $found; $next !== false && abs($next - $inSection) <= abs($found - $inSection); $next = strpos($text, $words, $next + 1)) {
                $found = $next;
            }
            $place = new Place($number, mb_strlen(substr($text, 0, $found + strlen($before))));
            $between = abs($this->starts[$number] + $place->character - $expected);
            if ($between < $distance) {
                [$nearest, $distance] = [$place, $between];
            }
        }

        return $nearest;
    }

    /** @return Generator<int, int> how far each section is from the expected place, by its number and the nearest first */
    private function sectionsAround(int $expected): Generator
    {
        $count = count($this->layout->sections);
        $next = 1;
        while ($next <= $count && $this->starts[$next + 1] < $expected) {
            ++$next;
        }
        $previous = $next - 1;
        while ($previous >= 1 || $next <= $count) {
            $behind = $next > $count ? PHP_INT_MAX : max(0, $this->starts[$next] - $expected);
            $before = $previous < 1 ? PHP_INT_MAX : $expected - $this->starts[$previous + 1];
            [$number, $away] = $behind <= $before ? [$next++, $behind] : [$previous--, $before];
            if (isset($this->sections[$number])) {
                yield $number => $away;
            }
        }
    }
}
