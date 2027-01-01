<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Service;

use App\Shared\Domain\Service\NameKey;
use App\SpokenAudio\Domain\ValueObject\FeedEntry;
use App\SpokenAudio\Domain\ValueObject\ListedEpisode;

/**
 * Tells which stored episode an entry of the feed is: the one with its ID, or else one that the feed lists under no ID any
 * more and that has its file, or its title and day. A publisher who changes programs often gives all episodes new IDs.
 */
final class FeedMatching
{
    /** @var array<string, ListedEpisode> */
    private array $byKey;
    /** @var array<string, ListedEpisode> */
    private array $leftByAddress = [];
    /** @var array<string, ListedEpisode> */
    private array $leftByName = [];

    /**
     * @param list<ListedEpisode> $stored
     * @param list<string>        $keys   of all entries that the feed has now
     */
    public function __construct(array $stored, array $keys)
    {
        $this->byKey = array_column($stored, null, 'key');
        foreach (array_diff_key($this->byKey, array_fill_keys($keys, true)) as $left) {
            $this->leftByAddress[$left->address] ??= $left;
            $this->leftByName[self::name($left->title, $left->day)] ??= $left;
        }
    }

    public function episodeOf(FeedEntry $entry): ?ListedEpisode
    {
        $known = $this->byKey[$entry->key()] ?? null;
        if ($known !== null || $this->leftByAddress === []) {
            return $known;
        }
        $day = $entry->facts->date?->day;
        $left = $this->leftByAddress[$entry->address] ?? ($day === null ? null : $this->leftByName[self::name((string) $entry->facts->title, $day)] ?? null);
        if ($left !== null) {
            // No other entry is the same episode.
            unset($this->leftByAddress[$left->address], $this->leftByName[self::name($left->title, $left->day)]);
        }

        return $left;
    }

    private static function name(string $title, string $day): string
    {
        return "{$day} " . NameKey::of($title);
    }
}
