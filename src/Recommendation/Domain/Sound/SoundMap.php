<?php

declare(strict_types=1);

namespace App\Recommendation\Domain\Sound;

use InvalidArgumentException;

/**
 * The measured songs as points, and which of them lie near a song. The numbers of all points are in
 * one packed array, because the search reads every one of them for every song asked about.
 */
final class SoundMap
{
    /** Songs further apart do not sound alike; docs/verification/similar-sound.md has the figures. */
    public const float LIMIT = 2.0;

    /** The nearest songs kept while the search runs; an album has at most a few places among them. */
    private const int KEPT = 200;

    private const int NUMBERS = SoundMeasure::COUNT;

    /** @var list<string> */
    private array $songs = [];

    /** @var list<string> */
    private array $albums = [];

    /** @var list<float> */
    private array $numbers = [];

    /** @var array<string, int> */
    private array $places = [];

    /** @param list<float> $sound */
    public function add(string $song, string $album, array $sound): void
    {
        if (count($sound) !== self::NUMBERS) {
            throw new InvalidArgumentException('A sound has ' . self::NUMBERS . ' numbers.');
        }
        $this->places[$song] = count($this->songs);
        $this->songs[] = $song;
        $this->albums[] = $album;
        array_push($this->numbers, ...$sound);
    }

    /**
     * @return array<string, float> up to $count songs, the nearest first, with a score from 1 for the
     *                              same sound down to 0 at the limit; empty for a song that is not on the map
     */
    public function near(string $song, int $count, int $perAlbum): array
    {
        $place = $this->places[$song] ?? null;
        if ($place === null) {
            return [];
        }

        $near = $taken = [];
        foreach ($this->nearest($place) as $other => $square) {
            $album = $this->albums[$other];
            $taken[$album] = ($taken[$album] ?? 0) + 1;
            if ($taken[$album] > $perAlbum) {
                continue;
            }
            $near[$this->songs[$other]] = 1 - sqrt($square) / self::LIMIT;
            if (count($near) === $count) {
                break;
            }
        }

        return $near;
    }

    /** @return array<int, float> the squared distances by place, the nearest first */
    private function nearest(int $place): array
    {
        $numbers = $this->numbers;
        [$a, $b, $c, $d] = $own = array_slice($numbers, $place * self::NUMBERS, self::NUMBERS);
        $limit = self::LIMIT ** 2;
        $near = [];
        foreach ($this->songs as $other => $_) {
            $offset = $other * self::NUMBERS;
            // The first numbers tell songs apart best, so they settle most pairs.
            $square = ($a - $numbers[$offset]) ** 2 + ($b - $numbers[$offset + 1]) ** 2 + ($c - $numbers[$offset + 2]) ** 2 + ($d - $numbers[$offset + 3]) ** 2;
            if ($square >= $limit || $other === $place) {
                continue;
            }
            for ($index = 4; $index < self::NUMBERS; $index++) {
                $square += ($own[$index] - $numbers[$offset + $index]) ** 2;
            }
            if ($square >= $limit) {
                continue;
            }
            $near[$other] = $square;
            if (count($near) === 2 * self::KEPT) {
                asort($near);
                $near = array_slice($near, 0, self::KEPT, true);
                $limit = array_last($near);
            }
        }
        asort($near);

        return $near;
    }
}
