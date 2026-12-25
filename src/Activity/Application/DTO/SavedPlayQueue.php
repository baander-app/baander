<?php

declare(strict_types=1);

namespace App\Activity\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** The songs a member lined up in one client, to go on with in another. A song can be in it more than once. */
final readonly class SavedPlayQueue
{
    /** The longest queue that is kept, as long as the longest playlist. */
    public const int MAXIMUM_SONGS = 10_000;

    public const int MAXIMUM_CLIENT_NAME = 64;

    /**
     * @param non-empty-list<Uuid> $songs
     * @param int                  $current  the place of the current song, from zero
     * @param int                  $position in the current song, in milliseconds
     * @param string               $client   the name the client gave itself
     */
    public function __construct(
        public array $songs,
        public int $current,
        public int $position,
        public string $client,
        public DateTimeImmutable $savedAt,
    ) {
    }

    /**
     * The queue of the songs that can be used, or null when there is none. When the current song is
     * not among them, the next one that is becomes current from its start, or the last one when none
     * follows.
     *
     * @param list<?Uuid> $songs    null in the place of a song that cannot be used
     * @param int         $current  the place of the current song in $songs, from zero
     * @param int         $position in the current song, in milliseconds
     */
    public static function fromUsable(array $songs, int $current, int $position, string $client, DateTimeImmutable $savedAt): ?self
    {
        $usable = array_filter($songs);
        if ($usable === []) {
            return null;
        }
        $before = array_filter(array_slice($songs, 0, $current)) |> count(...);

        return new self(
            array_values($usable),
            min($before, count($usable) - 1),
            isset($songs[$current]) ? $position : 0,
            $client,
            $savedAt,
        );
    }

    /**
     * @param callable(Uuid): bool $isUsable
     *
     * @param-immediately-invoked-callable $isUsable
     */
    public function filter(callable $isUsable): ?self
    {
        return self::fromUsable(
            array_map(static fn (Uuid $song): ?Uuid => $isUsable($song) ? $song : null, $this->songs),
            $this->current,
            $this->position,
            $this->client,
            $this->savedAt,
        );
    }
}
