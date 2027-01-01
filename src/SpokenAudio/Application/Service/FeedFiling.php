<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\SpokenAudio\Application\DTO\FiledEntry;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Port\ReadFeedInterface;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\Service\FeedMatching;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\FeedEntry;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use Psr\Clock\ClockInterface;

/**
 * Files what a feed says as a show with its episodes. The caller holds the library's lock in an open transaction. An
 * episode that left its feed stays, because publishers often list the newest ones alone.
 */
final readonly class FeedFiling
{
    /** The episodes of a show. Without a limit, a feed whose IDs change with each reading would fill the database. */
    private const int MOST_EPISODES = 10_000;

    /** How many entries one statement files, so that their notes fit into the memory of a worker. */
    private const int AT_ONCE = 250;

    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private ClockInterface $clock,
    ) {}

    /**
     * @param list<string> $addresses further ones than those in the feed that can hold a key, such as that which a member typed
     * @param int          $most      how many of the newest entries
     */
    public function file(PodcastShow $show, PodcastFeed $feed, ReadFeedInterface $read, #[\SensitiveParameter] array $addresses, int $most = ReadFeedInterface::MOST_ENTRIES): void
    {
        $addresses = [$feed->getAddress()->url, ...$addresses, ...$read->facts->addresses] |> array_unique(...) |> array_values(...);
        $facts = self::showFacts($read->facts->show, $addresses, $feed->getAddress()->url);
        if ($show->describe($facts, new ShowFacts())) {
            $this->podcasts->saveShow($show);
        }
        $now = $this->clock->now();
        $stored = $this->feeds->episodes($show->getId());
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
                $this->feeds->file($feed, $batch, $now);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->feeds->file($feed, $batch, $now);
        }
        $this->feeds->dropOldest($show->getId(), self::MOST_EPISODES);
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
