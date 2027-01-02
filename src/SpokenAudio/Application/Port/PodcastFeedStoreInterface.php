<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledEntry;
use App\SpokenAudio\Application\DTO\RemovedEpisodes;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\ListedEpisode;
use DateTimeImmutable;

/** The feeds of shows, and the episodes as the feeds list them. Whoever writes holds the lock of the library. */
interface PodcastFeedStoreInterface
{
    public function find(Uuid $show): ?PodcastFeed;

    public function findByAddress(Uuid $library, FeedAddress $address): ?PodcastFeed;

    public function add(PodcastFeed $feed): void;

    public function save(PodcastFeed $feed): void;

    /** @return list<ListedEpisode> all that the show has from its feed */
    public function episodes(Uuid $show): array;

    /**
     * Stores new episodes, and what changed of the others, except in the fields that an administrator corrected.
     *
     * @param list<FiledEntry> $entries
     */
    public function file(PodcastFeed $feed, array $entries, DateTimeImmutable $now): void;

    /** Makes other subscriptions of the member wait until the open transaction ends, so that their number holds. */
    public function holdSubscriptions(Uuid $member): void;

    public function countOf(Uuid $member): int;

    /** @return list<Uuid> the shows whose feed is to be read now, the one that waits longest first */
    public function due(DateTimeImmutable $now, int $most): array;

    /** @return list<Uuid> the shows of a library, all of whose feeds are to be read now, also those that are asked no more */
    public function makeDue(Uuid $library, DateTimeImmutable $now): array;

    public function remove(Uuid $show): void;

    /** @return list<array{Uuid, Uuid}> the library and the show, for shows of kept libraries that have lost their feed and that nobody is deleting */
    public function withoutFeed(int $most): array;

    /**
     * Locks some episodes of a show, or the show itself when it has none left.
     *
     * @return (\Closure(): RemovedEpisodes)|null removes them with everybody's places and choices; null when the show is gone
     */
    public function lockSome(Uuid $show, int $most): ?\Closure;

    /** When the newest episode came out. */
    public function newest(Uuid $show): ?DateTimeImmutable;

    /**
     * Asks for the files of the newest episodes, except those that were here before.
     *
     * @return bool whether there is one to fetch
     */
    public function askForNewest(Uuid $show, int $count, DateTimeImmutable $now): bool;

    /**
     * Removes the oldest episodes beyond a number, of those that have no file and in which no member has a place or a mark.
     *
     * @return int how many it looked at; fewer than $atOnce when no more are left
     */
    public function dropOldest(Uuid $show, int $most, int $atOnce): int;
}
