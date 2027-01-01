<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\Exception\NoPodcastException;
use App\SpokenAudio\Application\Port\ReadFeedInterface;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\FeedEntry;
use App\SpokenAudio\Domain\ValueObject\FeedFacts;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Infrastructure\OutsideText;
use DateTimeImmutable;
use Generator;
use XMLReader;

/**
 * The feed of a podcast in a file (RSS 2.0 with the tags of iTunes). Everything in it comes from outside. No tree is
 * built of any part of it, because libxml takes 75 times the size of the text for one, which no limit of PHP counts. A
 * feed that breaks off says what stands before that.
 */
final readonly class FeedFile implements ReadFeedInterface
{
    /** Entries that are looked at, of which the newest ones are taken. */
    private const int MOST_ITEMS = 20_000;

    /** Files that are looked at in one entry. */
    private const int MOST_FILES = 20;

    /** Addresses of itself that count. Each of them is looked for in every text. */
    private const int MOST_ADDRESSES = 3;

    /** What of a text is looked at, in bytes. Notes that say more in markup are cut to 20,000 characters anyway. */
    private const int TEXT_BYTES = 262_144;

    /** A length beyond a week is none. */
    private const int LONGEST_MS = 604_800_000;

    private const array NAMESPACES = [
        'http://www.itunes.com/dtds/podcast-1.0.dtd' => 'itunes',
        'http://purl.org/rss/1.0/modules/content/' => 'content',
        'http://www.w3.org/2005/atom' => 'atom',
    ];

    private const array SHOW_TEXTS = ['title', 'itunes:title', 'itunes:author', 'description', 'itunes:summary', 'itunes:new-feed-url'];
    private const array ITEM_TEXTS = ['title', 'itunes:title', 'pubDate', 'guid', 'itunes:season', 'itunes:episode', 'itunes:duration', 'content:encoded', 'description', 'itunes:summary'];

    /** What of an entry says whether it counts, when it came out and which one it is. */
    private const array ITEM_KEYS = ['pubDate', 'guid'];

    /**
     * @param array<int, int>    $dates   the second at which each entry came out, by its place in the feed
     * @param array<int, string> $keys    by its place
     * @param \Closure(): void   $breathe
     */
    private function __construct(
        private string $path,
        public FeedFacts $facts,
        public int $count,
        private array $dates,
        private array $keys,
        private DateTimeImmutable $now,
        private \Closure $breathe,
    ) {}

    /**
     * @param string            $path    of a file that is changed: what ends the reading of a feed is mended in it
     * @param ?\Closure(): void $breathe called again and again while the feed is read, which can take seconds
     *
     * @throws NoPodcastException for anything but a feed with a title and an entry that has an audio file
     */
    public static function open(string $path, DateTimeImmutable $now = new DateTimeImmutable(), ?\Closure $breathe = null): self
    {
        $breathe ??= static function (): void {};
        if (!FeedRepair::toUtf8($path, $breathe)) {
            throw new NoPodcastException();
        }
        $isCut = FeedRepair::cutCrafted($path, $breathe);
        [$isWhole, $feed] = self::survey($path, $now, $breathe);
        if (!$isWhole && !$isCut) {
            FeedRepair::mend($path, $breathe);
            FeedRepair::cutCrafted($path, $breathe);
            [, $feed] = self::survey($path, $now, $breathe);
        }

        return $feed ?? throw new NoPodcastException();
    }

    #[\Override]
    public function keys(): array
    {
        return array_values(array_intersect_key($this->keys, $this->newest(self::MOST_ENTRIES)));
    }

    /** @return Generator<int, FeedEntry> */
    #[\Override]
    public function entries(int $most = self::MOST_ENTRIES): Generator
    {
        $newest = $this->newest($most);
        $place = 0;
        foreach (self::elements($this->path, $this->breathe) as $name => $reader) {
            if ($name !== 'item') {
                continue;
            }
            $entry = isset($newest[$place++]) ? self::entry($reader, self::ITEM_TEXTS, $this->now) : null;
            if ($entry !== null) {
                yield $entry;
            }
        }
    }

    /** @return array<int, int> */
    private function newest(int $most): array
    {
        $newest = $this->dates;
        arsort($newest);

        return array_slice($newest, 0, $most, true);
    }

    /**
     * Reads what the feed says of itself, and of each entry as much as it takes to choose the newest ones.
     *
     * @param \Closure(): void $breathe
     *
     * @return array{bool, ?self} whether the feed was read to its end, and null for what is no podcast
     */
    private static function survey(string $path, DateTimeImmutable $now, \Closure $breathe): array
    {
        $texts = $dates = $keys = $addresses = [];
        $last = $now->getTimestamp();
        $place = -1;
        $elements = self::elements($path, $breathe);
        foreach ($elements as $name => $reader) {
            if ($name === 'item') {
                $entry = self::entry($reader, self::ITEM_KEYS, $now);
                ++$place;
                if ($entry !== null) {
                    // One without a date stands where the feed has it.
                    $dates[$place] = $last = $entry->facts->date?->at->getTimestamp() ?? $last;
                    $keys[$place] = $entry->key();
                }
            } elseif ($name === 'atom:link') {
                $address = $reader->getAttribute('rel') === 'self' ? self::address($reader->getAttribute('href')) : null;
                if ($address !== null && count($addresses) < self::MOST_ADDRESSES) {
                    $addresses[] = $address;
                }
            } elseif (!isset($texts[$name])) {
                // The first of several counts.
                $texts[$name] = match (true) {
                    $name === 'itunes:image' => (string) $reader->getAttribute('href'),
                    $name === 'image' => self::children($reader, ['url'])[0]['url'] ?? '',
                    in_array($name, self::SHOW_TEXTS, true) => self::text($reader),
                    default => '',
                };
            }
        }
        $show = new ShowFacts(
            title: self::line($texts['title'] ?? null) ?? self::line($texts['itunes:title'] ?? null),
            author: self::line($texts['itunes:author'] ?? null),
            description: self::longest($texts['description'] ?? null, $texts['itunes:summary'] ?? null),
        );

        return [$elements->getReturn(), $show->title === null || $dates === [] ? null : new self($path, new FeedFacts(
            $show->cut(),
            picture: self::address($texts['itunes:image'] ?? null) ?? self::address($texts['image'] ?? null),
            movedTo: self::address($texts['itunes:new-feed-url'] ?? null),
            addresses: $addresses,
        ), min(count($dates), self::MOST_ENTRIES), $dates, $keys, $now, $breathe)];
    }

    /**
     * The elements of the channel, each as the reader that stands on it. Who takes one may read to its end.
     *
     * @param \Closure(): void $breathe
     *
     * @return Generator<string, XMLReader, void, bool> whether the end of the feed was reached
     */
    private static function elements(string $path, \Closure $breathe): Generator
    {
        $reader = @XMLReader::open($path, null, LIBXML_NONET);
        if (!$reader instanceof XMLReader) {
            throw new NoPodcastException();
        }
        try {
            $names = [];
            $items = $seen = 0;
            $isWhole = false;
            $goesOn = @$reader->read();
            while ($goesOn) {
                // It is not needed, and can define entities that grow.
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new NoPodcastException();
                }
                $isWhole = $reader->depth === 0 && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement);
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    $goesOn = @$reader->read();
                    continue;
                }
                $name = $names[$reader->depth] = self::name($reader);
                if ($reader->depth === 0 && $name !== 'rss') {
                    throw new NoPodcastException();
                }
                if ($reader->depth === 2) {
                    $items += $name === 'item' ? 1 : 0;
                    if ($items > self::MOST_ITEMS) {
                        return true;
                    }
                    if (++$seen % 100 === 0) {
                        $breathe();
                    }
                    yield $name => $reader;
                    $goesOn = @$reader->next();
                    continue;
                }
                // Nothing but the channel of a feed is looked into.
                $goesOn = $reader->depth === 0 || $name === 'channel' ? @$reader->read() : @$reader->next();
            }

            return $isWhole;
        } finally {
            $reader->close();
        }
    }

    /** @param list<string> $wanted the texts that are read */
    private static function entry(XMLReader $reader, array $wanted, DateTimeImmutable $now): ?FeedEntry
    {
        [$texts, $files] = self::children($reader, $wanted);
        $file = array_find($files, self::isAudio(...));
        if ($file === null) {
            return null;
        }
        $date = EpisodeDate::fromText($texts['pubDate'] ?? null, DateSource::Feed);
        $date = $date !== null && $date->at > $now->modify('+1 day') ? null : $date;
        $facts = new EpisodeFacts(
            // The name of the file stays out of it, because the key of a subscriber can stand there.
            title: self::line($texts['title'] ?? null) ?? self::line($texts['itunes:title'] ?? null) ?? rtrim("Episode {$date?->day}"),
            date: $date,
            season: self::number($texts['itunes:season'] ?? ''),
            number: self::number($texts['itunes:episode'] ?? ''),
            description: self::longest($texts['content:encoded'] ?? null, $texts['description'] ?? null, $texts['itunes:summary'] ?? null),
            guid: OutsideText::clean($texts['guid'] ?? null),
        );

        return new FeedEntry(
            $facts->cut(),
            (string) self::address($file['url']),
            strtolower(trim($file['type'])) ?: null,
            self::number($file['length']) ?: null,
            self::length($texts['itunes:duration'] ?? ''),
        );
    }

    /**
     * Many feeds state no type, or one that says nothing.
     *
     * @param array{url: string, type: string, length: string} $file
     */
    private static function isAudio(array $file): bool
    {
        if (self::address($file['url']) === null) {
            return false;
        }
        $type = strtolower(trim($file['type']));
        $extension = strtolower(pathinfo((string) parse_url($file['url'], PHP_URL_PATH), PATHINFO_EXTENSION));

        return preg_match('~^(?:video|image|text)/|pdf|epub|zip~', $type) !== 1
            && (str_starts_with($type, 'audio/') || !in_array($extension, ['mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'pdf', 'epub', 'zip', 'jpg', 'jpeg', 'png'], true));
    }

    /**
     * Reads the elements below the one on which the reader stands.
     *
     * @param list<string> $wanted
     *
     * @return array{array<string, string>, list<array{url: string, type: string, length: string}>} the wanted texts by their name, of several the first, and the files
     */
    private static function children(XMLReader $reader, array $wanted): array
    {
        $texts = $files = [];
        $depth = $reader->depth;
        $goesOn = !$reader->isEmptyElement && @$reader->read();
        while ($goesOn && $reader->depth > $depth) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                $goesOn = @$reader->read();
                continue;
            }
            $name = self::name($reader);
            if ($name === 'enclosure' && count($files) < self::MOST_FILES) {
                $files[] = ['url' => (string) $reader->getAttribute('url'), 'type' => (string) $reader->getAttribute('type'), 'length' => (string) $reader->getAttribute('length')];
            } elseif (in_array($name, $wanted, true) && !isset($texts[$name])) {
                $texts[$name] = self::text($reader);
            }
            $goesOn = @$reader->next();
        }

        return [$texts, $files];
    }

    /** The text in the element on which the reader stands. Its own way to read one builds a tree. */
    private static function text(XMLReader $reader): string
    {
        $text = '';
        $depth = $reader->depth;
        while (!$reader->isEmptyElement || $reader->depth > $depth) {
            if (!@$reader->read() || $reader->depth <= $depth) {
                break;
            }
            if (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true) && strlen($text) < self::TEXT_BYTES) {
                $text .= substr($reader->value, 0, self::TEXT_BYTES - strlen($text));
            }
        }

        return $text;
    }

    /** With the usual prefix of its namespace, whatever the feed calls it, or whether it declares it at all. */
    private static function name(XMLReader $reader): string
    {
        $prefix = self::NAMESPACES[strtolower($reader->namespaceURI)] ?? null;

        return $prefix === null ? $reader->name : "{$prefix}:{$reader->localName}";
    }

    /** One line, whose entities many feeds write twice. */
    private static function line(?string $text): ?string
    {
        $plain = html_entity_decode($text ?? '', ENT_QUOTES | ENT_HTML5) |> OutsideText::clean(...);

        return $plain === null ? null : OutsideText::clean((string) preg_replace('/\s+/u', ' ', $plain));
    }

    /** The notes that say the most: some feeds put a summary into one tag and all of it into another. */
    private static function longest(?string ...$texts): ?string
    {
        $prose = array_map(OutsideText::prose(...), $texts) |> (static fn (array $texts): array => array_filter($texts, is_string(...)));
        usort($prose, static fn (string $one, string $other): int => mb_strlen($other) <=> mb_strlen($one));

        return $prose[0] ?? null;
    }

    private static function address(?string $text): ?string
    {
        $address = trim($text ?? '');

        return preg_match('~^https?://[^\s/]+~i', $address) === 1 && strlen($address) <= 4000 ? $address : null;
    }

    private static function number(string $text): ?int
    {
        return preg_match('/^\d{1,15}$/D', trim($text)) === 1 ? (int) trim($text) : null;
    }

    /** `3723`, `62:03` and `1:02:03`, also with a part of a second. */
    private static function length(string $text): ?int
    {
        if (preg_match('/^(?:(?:(\d{1,4}):)?(\d{1,5}):)?(\d{1,7})(?:\.\d+)?$/D', trim($text), $parts) !== 1) {
            return null;
        }
        $length = ((int) $parts[1] * 3600 + (int) $parts[2] * 60 + (int) $parts[3]) * 1000;

        return $length > 0 && $length <= self::LONGEST_MS ? $length : null;
    }
}
