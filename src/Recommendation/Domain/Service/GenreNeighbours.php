<?php

declare(strict_types=1);

namespace App\Recommendation\Domain\Service;

/**
 * Which songs share the most genres with a song: the genres both have, as a share of the genres
 * either has. Songs with the same genres form a group, so a library with few combinations of genres
 * is compared fast. Where every song has tags of its own, the genres lead to the groups that share
 * any, and only as many close groups are kept as a song has neighbours.
 *
 * Many songs share exactly the same genres. A song takes its neighbours from a group on both sides of
 * its own place in it, so every member is suggested about equally often, and two members of a group
 * suggest each other or neither does.
 */
final class GenreNeighbours
{
    private const float LEAST_OVERLAP = 0.3;

    /** @var array<string, int> the number of each genre's name */
    private array $genres = [];

    /** @var array<string, int> the group of each combination of genres */
    private array $groups = [];

    /** @var list<string> the genres of each group, by their numbers */
    private array $combinations = [];

    /** @var list<int> how many genres each group has */
    private array $sizes = [];

    /** @var list<list<string>> the songs of each group */
    private array $members = [];

    /** @var array<int, list<int>> the groups that have a genre, by its number */
    private array $having = [];

    /** @var array<string, int> each song's group */
    private array $groupOf = [];

    /** @var array<string, int> each song's place in its group */
    private array $placeOf = [];

    /** @var array<int, array<int, float>> the groups close to a group, the closest first */
    private array $close = [];

    /** @param positive-int $count how many neighbours a song gets at most */
    public function __construct(private readonly int $count)
    {
    }

    /** @param list<string> $genres */
    public function add(string $song, array $genres): void
    {
        if ($genres === []) {
            return;
        }
        $numbers = [];
        foreach ($genres as $genre) {
            $number = $this->genres[$genre] ??= count($this->genres);
            $numbers[$number] = $number;
        }
        sort($numbers);
        $combination = implode(',', $numbers);
        $group = $this->groups[$combination] ?? null;
        if ($group === null) {
            $group = $this->groups[$combination] = count($this->combinations);
            $this->combinations[] = $combination;
            $this->sizes[] = count($numbers);
            $this->members[] = [];
            foreach ($numbers as $number) {
                $this->having[$number][] = $group;
            }
        }
        $this->groupOf[$song] = $group;
        $this->placeOf[$song] = count($this->members[$group]);
        $this->members[$group][] = $song;
        $this->close = [];
    }

    /** @return array<string, float> the neighbours with the overlap of their genres, the largest first */
    public function of(string $song): array
    {
        $group = $this->groupOf[$song] ?? null;
        if ($group === null) {
            return [];
        }

        $place = $this->placeOf[$song];
        $neighbours = [];
        foreach ($this->close[$group] ??= $this->closeTo($group) as $other => $overlap) {
            $members = $this->members[$other];
            $size = count($members);
            for ($step = 0; $step <= intdiv($size, 2); $step++) {
                foreach ([$place + $step, $place % $size - $step + $size] as $position) {
                    $neighbour = $members[$position % $size];
                    if ($neighbour === $song) {
                        continue;
                    }
                    $neighbours[$neighbour] = $overlap;
                    if (count($neighbours) === $this->count) {
                        return $neighbours;
                    }
                }
            }
        }

        return $neighbours;
    }

    /** @return array<int, float> */
    private function closeTo(int $group): array
    {
        $shared = [];
        foreach (explode(',', $this->combinations[$group]) as $genre) {
            foreach ($this->having[(int) $genre] as $other) {
                $shared[$other] = ($shared[$other] ?? 0) + 1;
            }
        }
        $overlaps = [];
        foreach ($shared as $other => $both) {
            $overlap = (float) $both / ($this->sizes[$group] + $this->sizes[$other] - $both);
            if ($overlap >= self::LEAST_OVERLAP) {
                $overlaps[$other] = $overlap;
            }
        }
        arsort($overlaps);

        // Every group has a song to give, except the asking song's own when it is alone in it.
        return array_slice($overlaps, 0, $this->count + 1, true);
    }
}
