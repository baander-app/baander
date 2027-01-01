<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\Exception\NoPodcastException;
use App\SpokenAudio\Domain\ValueObject\DateSource;
use App\SpokenAudio\Domain\ValueObject\FeedEntry;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Infrastructure\Feed\FeedFile;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FeedFileTest extends TestCase
{
    private const string NOW = '2027-01-01T06:00:00Z';

    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'feed-') ?: throw new \RuntimeException('No temporary file.');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testAShowAndItsEpisodesAreReadAsTheFeedHasThem(): void
    {
        $feed = $this->open((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/Podcasts/feeds/havnesnak.xml'));

        self::assertEquals(new ShowFacts('Havnesnak', 'Ghita Nørby & Ove Sprogøe', "Om skibe, kajer og kaffe.\nHver torsdag."), $feed->facts->show);
        self::assertSame('https://media.baander.app/havnesnak.jpg', $feed->facts->picture);
        self::assertSame(['https://media.baander.app/havnesnak.xml?key=hemmelig'], $feed->facts->addresses);
        self::assertNull($feed->facts->movedTo);

        $entries = iterator_to_array($feed->entries(), false);
        self::assertSame(['Den gamle mole', 'Fyret & tågen', 'Kajen før jul'], array_map(static fn (FeedEntry $entry): ?string => $entry->facts->title, $entries));
        $first = $entries[0];
        self::assertSame(
            ['havnesnak-3', 2, 7, '2026-12-31', DateSource::Feed, "Ghita Nørby går en tur på molen.\n\nMed kaffe."],
            [$first->facts->guid, $first->facts->season, $first->facts->number, $first->facts->date?->day, $first->facts->date?->source, $first->facts->description],
        );
        self::assertSame(
            ['https://media.baander.app/3.mp3?key=hemmelig&from=feed', 'audio/mpeg', 48_000_000, 3_723_000],
            [$first->address, $first->type, $first->size, $first->length],
        );
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('entries')]
    public function testAnEntryIsReadInTheFormsThatFeedsHave(string $item, array $expected): void
    {
        $entry = $this->entry($item);

        self::assertNotNull($entry);
        $read = ['title' => $entry->facts->title, 'description' => $entry->facts->description, 'day' => $entry->facts->date?->day, 'guid' => $entry->facts->guid,
            'length' => $entry->length, 'size' => $entry->size, 'type' => $entry->type, 'address' => $entry->address, 'season' => $entry->facts->season];
        self::assertSame($expected, array_intersect_key($read, $expected));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function entries(): iterable
    {
        $file = '<enclosure url="https://media.baander.app/a.mp3" type="audio/mpeg" length="5"/>';
        yield 'seconds' => [$file . '<itunes:duration>3723</itunes:duration>', ['length' => 3_723_000]];
        yield 'minutes' => [$file . '<itunes:duration> 62:03 </itunes:duration>', ['length' => 3_723_000]];
        yield 'hours' => [$file . '<itunes:duration>1:02:03.5</itunes:duration>', ['length' => 3_723_000]];
        yield 'no length' => [$file . '<itunes:duration>about an hour</itunes:duration>', ['length' => null]];
        yield 'a length of nothing' => [$file . '<itunes:duration>0</itunes:duration>', ['length' => null]];
        yield 'notes that say more' => [$file . '<description>Kort</description><content:encoded><![CDATA[<p>Det hele</p><p>står her</p>]]></content:encoded>', ['description' => "Det hele\nstår her"]];
        yield 'notes of which the summary says more' => [$file . '<description>Det hele står her</description><content:encoded>Kort</content:encoded>', ['description' => 'Det hele står her']];
        yield 'notes in markup without quotes' => [$file . '<description>A &amp; B &lt;b&gt;fed&lt;/b&gt;</description>', ['description' => 'A & B fed']];
        yield 'a title whose entities are written twice' => ['<title>Fyret &amp;amp; tågen</title>' . $file, ['title' => 'Fyret & tågen']];
        yield 'a title of iTunes alone' => ['<itunes:title>Molen</itunes:title>' . $file, ['title' => 'Molen']];
        yield 'no title' => ['<enclosure url="https://media.baander.app/Den%20gamle%20mole.mp3"/>', ['title' => 'Episode', 'size' => null, 'type' => null]];
        yield 'no title but a date' => [$file . '<pubDate>Thu, 31 Dec 2026 06:00:00 GMT</pubDate>', ['title' => 'Episode 2026-12-31']];
        yield 'a date in another zone' => [$file . '<pubDate>Thu, 31 Dec 2026 23:30:00 -0500</pubDate>', ['day' => '2026-12-31']];
        yield 'a date with the wrong weekday and the name of a zone' => [$file . '<pubDate>Mon, 31 Dec 2026 23:30 GMT</pubDate>', ['day' => '2026-12-31']];
        yield 'a date a few hours ahead' => [$file . '<pubDate>Fri, 01 Jan 2027 20:00:00 GMT</pubDate>', ['day' => '2027-01-01']];
        yield 'a date next year' => [$file . '<pubDate>Sat, 01 Jan 2028 20:00:00 GMT</pubDate>', ['day' => null]];
        yield 'no date' => [$file . '<pubDate>soon</pubDate>', ['day' => null]];
        yield 'no ID' => [$file, ['guid' => null]];
        yield 'an impossible season' => [$file . '<itunes:season>12345678</itunes:season>', ['season' => null]];
        yield 'a type that says nothing' => ['<enclosure url="https://media.baander.app/a.m4a?x=.mp4" type="application/octet-stream"/>', ['type' => 'application/octet-stream']];
        yield 'audio behind a video' => ['<enclosure url="https://media.baander.app/a.mp4" type="video/mp4"/><enclosure url="https://media.baander.app/a.mp3" type="audio/mpeg"/>', ['address' => 'https://media.baander.app/a.mp3']];
        yield 'audio in a file whose name says video' => ['<enclosure url="https://media.baander.app/a.mp4" type="audio/mp4"/>', ['type' => 'audio/mp4']];
    }

    #[TestWith(['<title>Uden fil</title>'])]
    #[TestWith(['<enclosure url="https://media.baander.app/a.mp4" type="video/mp4"/>'])]
    #[TestWith(['<enclosure url="https://media.baander.app/a.mp4"/>'])]
    #[TestWith(['<enclosure url="https://media.baander.app/a.pdf" type="application/pdf"/>'])]
    #[TestWith(['<enclosure url="ftp://media.baander.app/a.mp3" type="audio/mpeg"/>'])]
    #[TestWith(['<enclosure url="" type="audio/mpeg"/>'])]
    public function testAnEntryWithoutAnAudioFileIsNone(string $item): void
    {
        self::assertNull($this->entry($item));
    }

    /** @param array{?string, ?string} $expected */
    #[DataProvider('documents')]
    public function testFeedsAreReadAsTheyAreWritten(string $document, array $expected): void
    {
        $feed = $this->open($document);

        self::assertSame($expected, [$feed->facts->show->title, iterator_to_array($feed->entries(), false)[0]->facts->title]);
    }

    /** @return iterable<string, array{string, array{?string, ?string}}> */
    public static function documents(): iterable
    {
        $item = '<item><title>%s</title><enclosure url="https://media.baander.app/a.mp3"/></item>';
        $feed = static fn (string $title, string $head = '<?xml version="1.0" encoding="UTF-8"?>', string $root = 'rss'): string => $head . "<{$root}><channel><title>{$title}</title>" . sprintf($item, $title) . "</channel></{$root}>";
        yield 'in Latin-1' => [mb_convert_encoding($feed('Søhest', '<?xml version="1.0" encoding="ISO-8859-1"?>'), 'ISO-8859-1'), ['Søhest', 'Søhest']];
        yield 'in Windows-1252 in single quotes' => [mb_convert_encoding($feed('Søhest – €', "<?xml version='1.0' encoding = 'Windows-1252' standalone='yes'?>"), 'Windows-1252'), ['Søhest – €', 'Søhest – €']];
        yield 'in Shift JIS' => [mb_convert_encoding($feed('表示ソ', '<?xml version="1.0" encoding="Shift_JIS"?>'), 'SJIS'), ['表示ソ', '表示ソ']];
        foreach (['UTF-16LE' => "\xFF\xFE", 'UTF-16BE' => "\xFE\xFF"] as $encoding => $mark) {
            $text = mb_convert_encoding($feed('Søhest 🐎', "\n<?xml version=\"1.0\" encoding=\"utf-16\"?>\n"), $encoding);
            yield "in {$encoding}" => [$mark . $text, ['Søhest 🐎', 'Søhest 🐎']];
            yield "in {$encoding} without a mark" => [$text, ['Søhest 🐎', 'Søhest 🐎']];
        }
        yield 'in UTF-8 that is declared as UTF-16' => [$feed('Søhest', '<?xml version="1.0" encoding="utf-16"?>'), ['Søhest', 'Søhest']];
        yield 'with a style sheet' => [$feed('Søhest', '<?xml version="1.0" encoding="UTF-8"?><?xml-stylesheet href="/feed.xsl" type="text/xsl"?>'), ['Søhest', 'Søhest']];
        yield 'with a byte order mark' => ["\u{FEFF}" . $feed('Søhest'), ['Søhest', 'Søhest']];
        yield 'behind empty lines' => ["\r\n\n  " . $feed('Søhest'), ['Søhest', 'Søhest']];
        yield 'without a declaration' => [$feed('Søhest', ''), ['Søhest', 'Søhest']];
        yield 'with an entity of HTML' => [$feed('Sø&nbsp;hest &amp; co'), ['Sø hest & co', 'Sø hest & co']];
        yield 'with an ampersand that is not written as one' => [$feed('Sø & hest & co'), ['Sø & hest & co', 'Sø & hest & co']];
        yield 'with a control character' => [$feed("Sø\x0Bhest"), ['Søhest', 'Søhest']];
        yield 'with a mistake beside marked text' => [$feed('<![CDATA[Sø &amp; hest]]> &eacute;t &unknown; &amp; <![CDATA[a&b]]>'), ['Sø & hest ét &unknown; & a&b', 'Sø & hest ét &unknown; & a&b']];
        yield 'that breaks off' => [substr($feed('Søhest'), 0, -strlen('</channel></rss>')) . '<item><title>Halv', ['Søhest', 'Søhest']];
        yield 'with prefixes that it does not declare' => ['<rss><channel><itunes:title>Søhest</itunes:title><item><itunes:title>Mole</itunes:title><enclosure url="https://media.baander.app/a.mp3"/></item></channel></rss>', ['Søhest', 'Mole']];
        yield 'with other prefixes for the same tags' => [
            '<rss xmlns:it="http://www.itunes.com/DTDs/Podcast-1.0.dtd"><channel><it:title>Søhest</it:title><item><it:title>Mole</it:title><enclosure url="https://media.baander.app/a.mp3"/></item></channel></rss>',
            ['Søhest', 'Mole'],
        ];
    }

    #[DataProvider('others')]
    public function testAnythingElseIsNoPodcast(string $document): void
    {
        $this->expectException(NoPodcastException::class);
        $this->open($document);
    }

    /** @return iterable<string, array{string}> */
    public static function others(): iterable
    {
        $item = '<item><title>A</title><enclosure url="https://media.baander.app/a.mp3"/></item>';
        yield 'nothing' => [''];
        yield 'space' => ["\n\n"];
        yield 'words' => ['Havnesnak'];
        yield 'audio' => ["ID3\x04\x00\x00\x00\x00\x00\x00\xFF\xFB"];
        foreach (['UTF-7', 'ISO-2022-JP', 'IBM037', 'x-unknown'] as $encoding) {
            yield "a feed in {$encoding}" => ["<?xml version=\"1.0\" encoding=\"{$encoding}\"?><rss><channel><title>A</title>{$item}</channel></rss>"];
        }
        yield 'a feed in UTF-7 that says something else first' => ["<?xml version=\"1.0 encoding='utf-8' \" encoding=\"UTF-7\"?>+ADw-rss+AD4-<channel><title>A</title>{$item}</channel></rss>"];
        yield 'two declarations' => ['<?xml version="1.0"?><?xml version="1.0" encoding="UTF-7"?><rss><channel><title>A</title>' . $item . '</channel></rss>'];
        yield 'a page' => ['<!DOCTYPE html><html><head><title>Havnesnak</title><link rel="alternate" type="application/rss+xml" href="/feed"></head><body><p>Hej<br></body></html>'];
        yield 'an Atom feed' => ['<feed xmlns="http://www.w3.org/2005/Atom"><title>Havnesnak</title><entry><title>A</title></entry></feed>'];
        yield 'a feed of news' => ['<rss><channel><title>Nyt</title><item><title>A</title><link>https://baander.app/a</link></item></channel></rss>'];
        yield 'a feed without a title' => ["<rss><channel>{$item}</channel></rss>"];
        yield 'an entry outside of the channel' => ["<rss><channel><title>A</title></channel>{$item}</rss>"];
        yield 'a document type' => ["<!DOCTYPE rss><rss><channel><title>A</title>{$item}</channel></rss>"];
        yield 'an entity that reads a file' => ["<!DOCTYPE rss [<!ENTITY x SYSTEM \"file:///etc/hostname\">]><rss><channel><title>&x;</title>{$item}</channel></rss>"];
        yield 'entities that grow' => ['<!DOCTYPE rss [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]><rss><channel><title>&b;</title>' . $item . '</channel></rss>'];
    }

    public function testTheNewestEntriesAreTakenWhateverTheirOrder(): void
    {
        $items = '';
        foreach ([3, 1, 5, null, 2, 4] as $day) {
            $items .= "<item><guid>{$day}</guid><enclosure url=\"https://media.baander.app/{$day}.mp3\"/>" . ($day === null ? '' : "<pubDate>0{$day} Dec 2026 06:00:00 GMT</pubDate>") . '</item>';
        }
        $feed = $this->open("<rss><channel><title>A</title>{$items}</channel></rss>");
        $taken = static fn (int $most): array => array_map(static fn (FeedEntry $entry): ?string => $entry->facts->guid, iterator_to_array($feed->entries($most), false));

        self::assertSame(['3', '5', null, '4'], $taken(4));
        self::assertSame(['5'], $taken(1));
        self::assertCount(6, $feed->keys());
    }

    public function testAFeedThatBreaksOffHasAllThatStandsBefore(): void
    {
        $items = array_map(static fn (int $number): string => "<item><title>Nr. {$number}</title><enclosure url=\"https://media.baander.app/{$number}.mp3\"/></item>", range(1, 100));

        $feed = $this->open('<rss><channel><title>Havnesnak</title>' . implode('', $items) . '<item><title>Halv');

        self::assertCount(100, iterator_to_array($feed->entries(), false));
    }

    public function testALongFeedTakesAsMuchMemoryAsAShortOne(): void
    {
        $peak = function (int $entries): int {
            $file = fopen($this->path, 'wb') ?: throw new \RuntimeException('The feed cannot be written.');
            fwrite($file, '<rss><channel><title>A</title>');
            $notes = str_repeat('Om skibe og kajer. ', 250);
            for ($number = 0; $number < $entries; ++$number) {
                fwrite($file, "<item><guid>{$number}</guid><description>{$notes}</description><enclosure url=\"https://media.baander.app/{$number}.mp3\"/></item>");
            }
            fwrite($file, '</channel></rss>');
            fclose($file);
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $read = 0;
            foreach (FeedFile::open($this->path)->entries() as $ignored) {
                ++$read;
            }
            self::assertSame(min($entries, FeedFile::MOST_ENTRIES), $read);

            return memory_get_peak_usage() - $before;
        };

        $short = $peak(10);
        self::assertLessThan($short + 2_000_000, $peak(6000));
    }

    public function testAnEntryIsKnownByItsIdOrElseByItsFile(): void
    {
        $key = fn (string $item): ?string => $this->entry($item)?->key();

        self::assertSame($key('<guid>7</guid><enclosure url="https://media.baander.app/a.mp3"/>'), $key('<guid isPermaLink="false"> 7 </guid><enclosure url="https://media.baander.app/b.mp3"/>'));
        self::assertNotSame($key('<enclosure url="https://media.baander.app/a.mp3"/>'), $key('<enclosure url="https://media.baander.app/b.mp3"/>'));
    }

    private function entry(string $item): ?FeedEntry
    {
        $space = 'xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:content="http://purl.org/rss/1.0/modules/content/"';
        // The second entry makes it a podcast whatever the first one is.
        $feed = $this->open("<rss {$space}><channel><title>A</title><item>{$item}</item><item><guid>other</guid><enclosure url=\"https://media.baander.app/other.mp3\"/></item></channel></rss>");
        $entries = iterator_to_array($feed->entries(), false);

        return $entries[0]->facts->guid === 'other' ? null : $entries[0];
    }

    private function open(string $document): FeedFile
    {
        file_put_contents($this->path, $document);

        return FeedFile::open($this->path, new DateTimeImmutable(self::NOW));
    }
}
