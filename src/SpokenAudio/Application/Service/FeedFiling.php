<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledEntry;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Port\ReadFeedInterface;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\FeedMatching;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\FeedEntry;
use App\SpokenAudio\Domain\ValueObject\ListedEpisode;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use Psr\Clock\ClockInterface;

/**
 * Files what a feed says as a show with its episodes. The caller holds the library's or the show's lock in an open
 * transaction. An episode that left its feed stays, because publishers often list the newest ones alone.
 */
final readonly class FeedFiling
{
    /** The episodes of a show. Without a limit, a feed whose IDs change with each reading would fill the database. */
    private const int MOST_EPISODES = 10_000;

    /** How many entries one statement files, so that their notes fit into the memory of a worker and nobody waits for it long. */
    public const int AT_ONCE = 150;

    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private ClockInterface $clock,
    ) {}

    /**
     * Files all of it at once, for a caller that holds nobody up.
     *
     * @param list<string> $addresses further ones than those in the feed that can hold a key, such as that which a member typed
     */
    public function file(PodcastShow $show, PodcastFeed $feed, ReadFeedInterface $read, #[\SensitiveParameter] array $addresses): void
    {
        $this->describe($show, $feed, $read, $addresses);
        $now = $this->clock->now();
        foreach ($this->portions($feed, $read, $addresses, $this->feeds->episodes($show->getId())) as $portion) {
            $this->feeds->file($feed, $portion, $now);
        }
        do {
            $isWithinLimit = $this->trim($show->getId());
        } while (!$isWithinLimit);
    }

    /** @param list<string> $addresses as for file() */
    public function describe(PodcastShow $show, PodcastFeed $feed, ReadFeedInterface $read, #[\SensitiveParameter] array $addresses): void
    {
        $facts = self::showFacts($read->facts->show, self::allAddresses($feed, $read, $addresses), $feed->getAddress()->url);
        if ($show->describe($facts, new ShowFacts())) {
            $this->podcasts->saveShow($show);
        }
    }

    /**
     * What the feed lists, with the episodes that it is, in portions for PodcastFeedStoreInterface::file(). Each is read
     * from the file when it is asked for, which takes longer than filing it, and so belongs between two transactions.
     *
     * @param list<string>        $addresses as for file()
     * @param list<ListedEpisode> $stored    what the show has from its feed
     * @param int                 $most      how many of the newest entries
     *
     * @return \Generator<int, non-empty-list<FiledEntry>>
     */
    public function portions(PodcastFeed $feed, ReadFeedInterface $read, #[\SensitiveParameter] array $addresses, array $stored, int $most = ReadFeedInterface::MOST_ENTRIES): \Generator
    {
        $addresses = self::allAddresses($feed, $read, $addresses);
        $matching = new FeedMatching($stored, $stored === [] ? [] : $read->keys());
        $batch = $keys = $episodes = [];
        foreach ($read->entries($most) as $entry) {
            $known = $matching->episodeOf($entry);
            // A feed that lists an ID twice means one episode, also when two stored ones got it.
            $key = $entry->key();
            if (isset($keys[$key]) || ($known !== null && isset($episodes[$known->id]))) {
                continue;
            }
            $batch[] = new FiledEntry(self::withoutAddresses($entry, $addresses), $known?->id, count($keys));
            $keys[$key] = true;
            $episodes[$known->id ?? ''] = true;
            if (count($batch) === self::AT_ONCE) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Takes some of the episodes beyond the limit from the show.
     *
     * @return bool whether no more are left
     */
    public function trim(Uuid $show): bool
    {
        return $this->feeds->dropOldest($show, self::MOST_EPISODES, self::AT_ONCE) < self::AT_ONCE;
    }

    /**
     * @param list<string> $addresses
     *
     * @return list<string>
     */
    private static function allAddresses(PodcastFeed $feed, ReadFeedInterface $read, #[\SensitiveParameter] array $addresses): array
    {
        return [$feed->getAddress()->url, ...$addresses, ...$read->facts->addresses] |> array_unique(...) |> array_values(...);
    }

    /** @param list<string> $addresses */
    public static function showFacts(ShowFacts $facts, #[\SensitiveParameter] array $addresses, #[\SensitiveParameter] string $feed): ShowFacts
    {
        $clean = array_reduce($addresses, static fn (ShowFacts $facts, string $address): ShowFacts => $facts->withoutFeed($address), $facts);

        // A title that is nothing but the address is still better than none.
        return new ShowFacts($clean->title ?? 'Podcast', $clean->author, $clean->description, $feed);
    }

    /** @param list<string> $addresses */
    private static function withoutAddresses(FeedEntry $entry, #[\SensitiveParameter] array $addresses): FeedEntry
    {
        $facts = $entry->facts;
        foreach ([$entry->address, ...$addresses] as $address) {
            $facts = $facts->withoutFeed($address);
        }

        return $entry->saying($facts->completedFrom(new EpisodeFacts('Episode')));
    }
}
