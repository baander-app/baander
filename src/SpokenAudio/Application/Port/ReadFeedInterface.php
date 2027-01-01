<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\SpokenAudio\Domain\ValueObject\FeedEntry;
use App\SpokenAudio\Domain\ValueObject\FeedFacts;

/** The feed of a podcast in a file, read one entry after the other. */
interface ReadFeedInterface
{
    /** The entries that a show takes from its feed. */
    public const int MOST_ENTRIES = 5000;

    public FeedFacts $facts { get; }

    /** How many entries there are to take. */
    public int $count { get; }

    /** @return list<string> what {@see FeedEntry::key()} gives for each entry to take */
    public function keys(): array;

    /** @return iterable<int, FeedEntry> the newest ones, in the order of the feed */
    public function entries(int $most = self::MOST_ENTRIES): iterable;
}
