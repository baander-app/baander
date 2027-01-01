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
use DOMDocument;
use DOMElement;
use Generator;
use XMLReader;

/**
 * The feed of a podcast in a file (RSS 2.0 with the tags of iTunes). Everything in it comes from outside. It is read one
 * entry after the other, so that a long feed takes no more memory than a short one. A feed that breaks off says what
 * stands before that.
 */
final readonly class FeedFile implements ReadFeedInterface
{

    /** What of a text is looked at, in bytes. Notes that say more in markup are cut to 20,000 characters anyway. */
    private const int TEXT_BYTES = 262_144;

    /** A length beyond a week is none. */
    private const int LONGEST_MS = 604_800_000;

    private const array NAMESPACES = [
        'http://www.itunes.com/dtds/podcast-1.0.dtd' => 'itunes',
        'http://purl.org/rss/1.0/modules/content/' => 'content',
        'http://www.w3.org/2005/atom' => 'atom',
    ];

    private function __construct(
        private string $path,
        public FeedFacts $facts,
        public int $count,
        /** @var array<int, int> the second at which each entry came out, by its place in the feed */
        private array $dates,
        private DateTimeImmutable $now,
    ) {}

    /** @throws NoPodcastException for anything but a feed with a title and an entry that has an audio file */
    public static function open(string $path, DateTimeImmutable $now = new DateTimeImmutable()): self
    {
        FeedRepair::dropLeadingSpace($path);
        if (self::isBroken($path)) {
            FeedRepair::mend($path);
        }
        $texts = $dates = [];
        $addresses = [];
        foreach (self::nodes($path) as $name => $node) {
            if ($name === 'item') {
                $entry = self::entry($node, $now);
                // One without a date stands where the feed has it.
                $dates[] = $entry === null ? null : $entry->facts->date?->at->getTimestamp() ?? array_last($dates) ?? $now->getTimestamp();
                continue;
            }
            $value = match ($name) {
                'itunes:image' => $node->getAttribute('href'),
                'image' => self::children($node)['url'] ?? '',
                'atom:link' => '',
                default => $node->textContent,
            };
            if ($name === 'atom:link' && $node->getAttribute('rel') === 'self') {
                $addresses[] = trim($node->getAttribute('href'));
            }
            // The first of several counts.
            $texts[$name] ??= substr($value, 0, self::TEXT_BYTES);
        }
        $show = new ShowFacts(
            title: self::line($texts['title'] ?? null) ?? self::line($texts['itunes:title'] ?? null),
            author: self::line($texts['itunes:author'] ?? null),
            description: self::longest($texts['description'] ?? null, $texts['itunes:summary'] ?? null),
        );
        $dates = array_filter($dates, is_int(...));
        if ($show->title === null || $dates === []) {
            throw new NoPodcastException();
        }

        return new self($path, new FeedFacts(
            $show->cut(),
            picture: self::address($texts['itunes:image'] ?? null) ?? self::address($texts['image'] ?? null),
            movedTo: self::address($texts['itunes:new-feed-url'] ?? null),
            addresses: array_values(array_filter($addresses)),
        ), min(count($dates), self::MOST_ENTRIES), $dates, $now);
    }

    #[\Override]
    public function keys(): array
    {
        $keys = [];
        foreach ($this->entries() as $entry) {
            $keys[] = $entry->key();
        }

        return $keys;
    }

    /** @return Generator<int, FeedEntry> */
    #[\Override]
    public function entries(int $most = self::MOST_ENTRIES): Generator
    {
        $newest = $this->dates;
        arsort($newest);
        $newest = array_slice($newest, 0, $most, true);
        $place = 0;
        foreach (self::nodes($this->path) as $name => $node) {
            if ($name !== 'item') {
                continue;
            }
            $entry = isset($newest[$place++]) ? self::entry($node, $this->now) : null;
            if ($entry !== null) {
                yield $entry;
            }
        }
    }

    /** Whether the reader stops before the end, which a single sign does that XML does not know. */
    private static function isBroken(string $path): bool
    {
        libxml_clear_errors();
        foreach (self::nodes($path) as $ignored) {
        }

        return libxml_get_last_error() !== false;
    }

    /**
     * The elements of the channel, each as a tree of its own.
     *
     * @return Generator<string, DOMElement>
     */
    private static function nodes(string $path): Generator
    {
        $reader = @XMLReader::open($path, null, LIBXML_NONET);
        if (!$reader instanceof XMLReader) {
            throw new NoPodcastException();
        }
        try {
            $names = [];
            $goesOn = @$reader->read();
            while ($goesOn) {
                // It is not needed, and can define entities that grow.
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw new NoPodcastException();
                }
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    $goesOn = @$reader->read();
                    continue;
                }
                $names[$reader->depth] = self::name($reader);
                if ($reader->depth === 2 && $names[0] === 'rss' && $names[1] === 'channel') {
                    $node = @$reader->expand(new DOMDocument());
                    if ($node instanceof DOMElement) {
                        yield $names[2] => $node;
                    }
                    $goesOn = @$reader->next();
                    continue;
                }
                // Nothing but the channel of a feed is looked into.
                $goesOn = $reader->depth < 2 && in_array($names[$reader->depth], ['rss', 'channel'], true) ? @$reader->read() : @$reader->next();
            }
        } finally {
            $reader->close();
        }
    }

    private static function entry(DOMElement $item, DateTimeImmutable $now): ?FeedEntry
    {
        $file = self::audioFile($item);
        if ($file === null) {
            return null;
        }
        $texts = self::children($item);
        $address = (string) self::address($file->getAttribute('url'));
        $date = EpisodeDate::fromText($texts['pubDate'] ?? null, DateSource::Feed);
        $facts = new EpisodeFacts(
            title: self::line($texts['title'] ?? null) ?? self::line($texts['itunes:title'] ?? null) ?? self::named($address),
            date: $date !== null && $date->at > $now->modify('+1 day') ? null : $date,
            season: self::number($texts['itunes:season'] ?? ''),
            number: self::number($texts['itunes:episode'] ?? ''),
            description: self::longest($texts['content:encoded'] ?? null, $texts['description'] ?? null, $texts['itunes:summary'] ?? null),
            guid: OutsideText::clean($texts['guid'] ?? null),
        );

        return new FeedEntry(
            $facts->cut(),
            $address,
            strtolower(trim($file->getAttribute('type'))) ?: null,
            self::number($file->getAttribute('length')) ?: null,
            self::length($texts['itunes:duration'] ?? ''),
        );
    }

    /** The first file of an entry that can be audio. Many feeds state no type, or one that says nothing. */
    private static function audioFile(DOMElement $item): ?DOMElement
    {
        foreach ($item->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->nodeName !== 'enclosure' || self::address($child->getAttribute('url')) === null) {
                continue;
            }
            $type = strtolower(trim($child->getAttribute('type')));
            $extension = strtolower(pathinfo((string) parse_url($child->getAttribute('url'), PHP_URL_PATH), PATHINFO_EXTENSION));
            $isOther = preg_match('~^(?:video|image|text)/|pdf|epub|zip~', $type) === 1
                || (!str_starts_with($type, 'audio/') && in_array($extension, ['mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'pdf', 'epub', 'zip', 'jpg', 'jpeg', 'png'], true));
            if (!$isOther) {
                return $child;
            }
        }

        return null;
    }

    /** @return array<string, string> the texts below an element by their name, of several the first */
    private static function children(DOMElement $element): array
    {
        $texts = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $texts[self::name($child)] ??= substr($child->textContent, 0, self::TEXT_BYTES);
            }
        }

        return $texts;
    }

    /** With the usual prefix of its namespace, whatever the feed calls it, or whether it declares it at all. */
    private static function name(XMLReader|DOMElement $element): string
    {
        $prefix = self::NAMESPACES[strtolower($element->namespaceURI ?? '')] ?? null;
        $name = $element instanceof XMLReader ? $element->name : $element->nodeName;

        return $prefix === null ? $name : "{$prefix}:{$element->localName}";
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

    private static function named(string $address): string
    {
        $name = pathinfo((string) parse_url($address, PHP_URL_PATH), PATHINFO_FILENAME) |> rawurldecode(...) |> OutsideText::clean(...);

        return $name ?? 'Episode';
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
