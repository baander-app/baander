<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/**
 * Where the parts of a book begin, as the number of a section and of a character in it.
 *
 * @phpstan-type Place array{int, int}
 */
final class Places
{
    private const int MAX_HEADINGS = 10_000;

    /** @var array<string, array{number: int, places: array<string, int>}> by the name of the file */
    private array $sections = [];

    /** @var array<int, int> the characters before each section, but for those that only links reach */
    private array $offsets = [];

    private int $length = 0;

    /** @var list<array{title: string, level: int, place: Place}> */
    private array $headings = [];

    /** @var list<Place> the sections that call themselves back matter */
    private array $backMatter = [];

    /** @param list<string> $wanted the ids whose places are asked for later */
    public function add(int $number, SpineItem $item, WrittenSection $section, array $wanted): void
    {
        $places = [];
        foreach ($wanted as $id) {
            $places[$id] = $section->count->place($id) ?? 0;
        }
        $this->sections[$item->name] ??= ['number' => $number, 'places' => $places];
        if (!$item->isLinear) {
            return;
        }
        $this->offsets[$number] = $this->length;
        $this->length += $section->count->length();
        if ($section->isBackMatter) {
            $this->backMatter[] = [$number, 0];
        }
        foreach ($section->headings as $heading) {
            if ($heading['title'] !== '' && count($this->headings) < self::MAX_HEADINGS) {
                $this->headings[] = ['title' => $heading['title'], 'level' => $heading['level'], 'place' => [$number, $heading['place']]];
            }
        }
    }

    /** @return Place|null null for a file that is no section */
    public function of(?string $file, ?string $fragment): ?array
    {
        $section = $this->sections[$file ?? ''] ?? null;

        return $section === null ? null : [$section['number'], $section['places'][$fragment ?? ''] ?? 0];
    }

    /**
     * Contents for a book that has none.
     *
     * @return list<array{title: string, depth: int, place: Place}>
     */
    public function headings(): array
    {
        $chapters = [];
        $levels = [];
        foreach ($this->headings as $heading) {
            // A level that the book passes over makes no step.
            $levels = array_filter($levels, static fn(int $level): bool => $level < $heading['level']);
            $chapters[] = ['title' => $heading['title'], 'depth' => count($levels), 'place' => $heading['place']];
            $levels[] = $heading['level'];
        }

        return $chapters;
    }

    /**
     * The first part behind the text. One in the first half of the book is none, such as a glossary that a book
     * begins with, and nobody who turns the pages comes to one that only links reach.
     *
     * @param list<array{type: string, file: ?string, fragment: ?string}> $marks
     *
     * @return Place|null
     */
    public function backMatter(array $marks): ?array
    {
        $places = [...$this->backMatter, ...array_map(fn(array $mark): ?array => $this->of($mark['file'], $mark['fragment']), $marks)];
        $behind = array_filter($places, fn(?array $place): bool => isset($this->offsets[$place[0] ?? 0]) && $this->offsets[$place[0]] + $place[1] > $this->length / 2);
        sort($behind);

        return $behind[0] ?? null;
    }
}
