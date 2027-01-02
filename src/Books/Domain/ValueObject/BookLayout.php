<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/**
 * What the text of a book is divided into: its sections, its contents, and where its back matter begins.
 *
 * @phpstan-type StoredLayout array{
 *     sections?: list<array{0: int, 1?: bool, 2?: array{float, float}|null, 3?: 'left'|'right'|'center'|null}>,
 *     chapters?: list<array{0: string, 1: int, 2?: int, 3?: int}>,
 *     backMatter?: array{int, int},
 *     rightToLeft?: bool,
 * }
 */
final readonly class BookLayout
{
    /**
     * @param list<Section> $sections in the order of the package
     * @param list<Chapter> $chapters in the order of the book's own contents
     * @param ?Place        $backMatter where the notes, the index and the like begin, when the book says so
     */
    public function __construct(
        public array $sections = [],
        public array $chapters = [],
        public ?Place $backMatter = null,
        public bool $isRightToLeft = false,
    ) {
    }

    /** Of the sections that one reads through. */
    public function characterCount(): int
    {
        return $this->charactersBefore(new Place(count($this->sections) + 1, 0));
    }

    /** Whether the book has the place. The one behind the last character of a section counts as its place. */
    public function has(Place $place): bool
    {
        $length = ($this->sections[$place->section - 1] ?? null)?->length;

        return $length !== null && $place->character >= 0 && $place->character <= $length;
    }

    /** The place itself, or the nearest one that the book has. */
    public function nearest(Place $place): Place
    {
        $section = min($place->section, count($this->sections)) |> (static fn (int $section): int => max(1, $section));
        $length = ($this->sections[$section - 1] ?? null)->length ?? 0;

        return new Place($section, $place->section > $section ? $length : max(0, min($place->character, $length)));
    }

    /** How many characters one reads before the place. */
    public function charactersBefore(Place $place): int
    {
        $count = 0;
        foreach (array_slice($this->sections, 0, $place->section) as $index => $section) {
            if ($section->isLinear) {
                $count += $index + 1 < $place->section ? $section->length : min($place->character, $section->length);
            }
        }

        return $count;
    }

    /** The share of the book before the place, from 0 to 1. */
    public function share(Place $place): float
    {
        return self::shareOf($this->charactersBefore($place), $this->characterCount());
    }

    /** Cut off and not rounded, so that no list shows a percent that the reader has not reached. */
    public static function shareOf(int $charactersBefore, int $characterCount): float
    {
        return $characterCount === 0 ? 0.0 : intdiv(10_000 * min($charactersBefore, $characterCount), $characterCount) / 10_000;
    }

    /** The place in a count of all characters, also of the sections that only a link reaches. */
    public function offset(Place $place): int
    {
        $before = array_slice($this->sections, 0, $place->section - 1);

        return array_reduce($before, static fn (int $count, Section $section): int => $count + $section->length, 0) + $place->character;
    }

    /** The share of all characters before the place, from 0 to 1, by which it is looked for in another text. */
    public function shareOfAll(Place $place): float
    {
        $characters = $this->offset(new Place(count($this->sections) + 1, 0));

        return $characters === 0 ? 0.0 : min(1.0, $this->offset($place) / $characters);
    }

    /** The title of the innermost chapter that the place lies in; null before the first one. */
    public function chapterAt(Place $place): ?string
    {
        $current = null;
        foreach ($this->chapters as $chapter) {
            if ($chapter->place !== null && !$place->isBefore($chapter->place)
                && ($current?->place === null || !$chapter->place->isBefore($current->place))) {
                $current = $chapter;
            }
        }

        return $current?->title;
    }

    /**
     * Whether a member has read the book who sees it up to a place, which stands behind the last character in sight:
     * nothing is left before the back matter, or else before the end of the last section. A note that only a link
     * reaches can stand behind both, and back matter that only a link reaches is never in sight.
     */
    public function isReadAt(Place $end): bool
    {
        if (($this->sections[$end->section - 1] ?? null)?->isLinear !== true) {
            return false;
        }
        if ($this->backMatter !== null && ($this->sections[$this->backMatter->section - 1] ?? null)?->isLinear === true) {
            return $this->charactersBefore($end) >= $this->charactersBefore($this->backMatter);
        }
        // Empty documents at the end show nothing that one could reach.
        $last = array_find_key(array_reverse($this->sections, true), static fn (Section $section): bool => $section->isLinear && $section->length > 0);

        return $last !== null && !$end->isBefore(new Place($last + 1, $this->sections[$last]->length));
    }

    /** @return StoredLayout what fromArray() reads; the defaults are left out, because a book can have thousands of sections */
    public function toArray(): array
    {
        return array_filter([
            'sections' => array_map(static fn (Section $section): array => match (true) {
                $section->fixedSize !== null || $section->side !== null => [$section->length, $section->isLinear, $section->fixedSize, $section->side],
                !$section->isLinear => [$section->length, false],
                default => [$section->length],
            }, $this->sections),
            'chapters' => array_map(static fn (Chapter $chapter): array => $chapter->place === null
                ? [$chapter->title, $chapter->depth]
                : [$chapter->title, $chapter->depth, $chapter->place->section, $chapter->place->character], $this->chapters),
            'backMatter' => $this->backMatter === null ? null : [$this->backMatter->section, $this->backMatter->character],
            'rightToLeft' => $this->isRightToLeft,
        ]);
    }

    /** @param StoredLayout $layout */
    public static function fromArray(array $layout): self
    {
        return new self(
            array_map(static fn (array $section): Section => new Section($section[0], $section[1] ?? true, $section[2] ?? null, $section[3] ?? null), $layout['sections'] ?? []),
            array_map(static fn (array $chapter): Chapter => new Chapter(
                $chapter[0],
                $chapter[1],
                isset($chapter[2], $chapter[3]) ? new Place($chapter[2], $chapter[3]) : null,
            ), $layout['chapters'] ?? []),
            isset($layout['backMatter']) ? new Place(...$layout['backMatter']) : null,
            $layout['rightToLeft'] ?? false,
        );
    }
}
