<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Infrastructure\Feed\OpmlFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OpmlFileTest extends TestCase
{
    private const string MOLE = '<outline type="rss" text="Molen" xmlUrl="https://media.baander.app/molen.xml"/>';

    /** @param array<array-key, string> $expected the names by the addresses */
    #[DataProvider('lists')]
    public function testTheListsOfOtherProgramsAreRead(string $file, array $expected): void
    {
        self::assertSame($expected, self::named(new OpmlFile()->read($file)));
    }

    /** @return iterable<string, array{string, array<array-key, string>}> */
    public static function lists(): iterable
    {
        $list = static fn (string $entries, string $head = '<?xml version="1.0" encoding="UTF-8"?>'): string => "{$head}\n<opml version=\"1.0\"><head><title>Podcasts</title></head><body>{$entries}</body></opml>";
        $mole = ['https://media.baander.app/molen.xml' => 'Molen'];
        $fyr = ['https://media.baander.app/fyret.xml?key=a&b=c' => 'Fyret & tågen'];
        $entry = '<outline text="Fyret &amp; tågen" xmlUrl="https://media.baander.app/fyret.xml?key=a&amp;b=c"/>';
        yield 'in the order of the list' => [$list($entry . self::MOLE), [...$fyr, ...$mole]];
        yield 'in groups' => [$list('<outline text="Havet"><outline text="Nord">' . self::MOLE . "</outline>{$entry}</outline>"), [...$mole, ...$fyr]];
        yield 'with another spelling of the attribute' => [$list('<outline text="Molen" xmlurl="https://media.baander.app/molen.xml"/><outline title="Kaj" XMLURL="https://media.baander.app/kaj.xml"/>'), [...$mole, 'https://media.baander.app/kaj.xml' => 'Kaj']];
        yield 'with a description in the text' => [$list('<outline title="Molen" text="' . str_repeat('Om &lt;b&gt;skibe&lt;/b&gt;. ', 12_000) . '" xmlUrl="https://media.baander.app/molen.xml"/>' . $entry), [...$mole, ...$fyr]];
        yield 'with an ampersand that is not written as one' => [$list('<outline text="Fyret & tågen" xmlUrl="https://media.baander.app/fyret.xml?key=a&b=c"/>' . self::MOLE), [...$fyr, ...$mole]];
        yield 'in UTF-16' => ["\xFF\xFE" . mb_convert_encoding($list($entry, '<?xml version="1.0" encoding="utf-16"?>'), 'UTF-16LE'), $fyr];
        yield 'with a byte order mark' => ["\u{FEFF}" . $list($entry), $fyr];
        $many = [];
        $entries = '';
        for ($number = 1; $number <= 100; ++$number) {
            $many[$number] = "Nr. {$number}";
            $entries .= "<outline text=\"Nr. {$number}\" xmlUrl=\"{$number}\"/>";
        }
        yield 'that breaks off' => ["<opml><body>{$entries}<outline text=\"Halv", $many];
        yield 'with brackets in a name' => [$list('<outline text="Molen <live> & mere" xmlUrl="a"/>' . self::MOLE), ['a' => 'Molen <live> & mere', ...$mole]];
        yield 'with quotation marks in a name' => [$list('<outline text="Den "gamle" mole" xmlUrl="a"/>' . self::MOLE), ['a' => 'Den', ...$mole]];
        yield 'with single quotation marks' => [$list("<outline text='Ove\"s kaj' xmlUrl='a'/>"), ['a' => 'Ove"s kaj']];
        yield 'with a comment and marked text' => [$list('<!-- <outline text="Kaj" xmlUrl="b"/> --><![CDATA[<outline xmlUrl="c"/>]]>' . self::MOLE), $mole];
        yield 'without entities that it declares itself' => ['<!DOCTYPE opml [<!ENTITY a SYSTEM "file:///etc/hostname">]>' . $list('<outline text="Molen &a;" xmlUrl="a"/>', ''), ['a' => 'Molen &a;']];
        yield 'without what is no podcast' => [$list('<outline text="Et link" type="link" url="https://baander.app"/><outline text="Tom" xmlUrl=" "/>' . self::MOLE), $mole];
        yield 'with an address that is none' => [$list('<outline text="Kaj" xmlUrl="kajen"/>'), ['kajen' => 'Kaj']];
        yield 'without a name' => [$list('<outline xmlUrl="https://media.baander.app/molen.xml?key=hemmelig"/><outline text=" " xmlUrl="kajen"/>'), ['https://media.baander.app/molen.xml?key=hemmelig' => 'media.baander.app', 'kajen' => 'Podcast']];
        yield 'with an address as the name' => [
            $list('<outline text="https://ove:hemmelig@media.baander.app/molen.xml" xmlUrl="https://ove:hemmelig@media.baander.app/molen.xml"/><outline text="ove:hemmelig@baander.app/a" xmlUrl="ove:hemmelig@baander.app/a"/>'),
            ['https://ove:hemmelig@media.baander.app/molen.xml' => 'media.baander.app', 'ove:hemmelig@baander.app/a' => 'Podcast'],
        ];
        yield 'with a name over several lines' => [$list('<outline text="  Molen&#10;  ved havet " xmlUrl="a"/>'), ['a' => 'Molen ved havet']];
        yield 'with a long name' => [$list('<outline text="' . str_repeat('ø', 400) . '" xmlUrl="a"/>'), ['a' => str_repeat('ø', 300)]];
    }

    #[DataProvider('others')]
    public function testAnythingElseIsRefused(string $reason, string $file): void
    {
        try {
            new OpmlFile()->read($file);
            self::fail('It was read.');
        } catch (SubscriptionRefusedException $refused) {
            self::assertSame($reason, $refused->reason->value);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function others(): iterable
    {
        $list = static fn (string $entries): string => "<opml version=\"1.0\"><body>{$entries}</body></opml>";
        yield 'nothing' => ['no_list', ''];
        yield 'words' => ['no_list', 'Molen'];
        yield 'a list without an address' => ['no_list', $list('<outline text="Molen"/>')];
        yield 'a page' => ['no_list', '<!DOCTYPE html><html><body>' . self::MOLE . '</body></html>'];
        yield 'a feed' => ['no_list', '<rss><channel><title>Molen</title>' . self::MOLE . '</channel></rss>'];
        yield 'too many podcasts' => ['list_too_long', $list(str_repeat(self::MOLE, 1001))];
        yield 'too large a file' => ['list_too_large', str_pad($list(self::MOLE), 4_194_305)];
    }

    /** A web worker reads a list while others wait for it. */
    #[DataProvider('craftedLists')]
    public function testACraftedListIsReadAtOnce(string $file): void
    {
        $worked = static fn (): float => getrusage() |> (static fn (array $use): float => $use['ru_utime.tv_sec'] + $use['ru_utime.tv_usec'] / 1e6);
        $begun = $worked();
        try {
            self::assertCount(1, new OpmlFile()->read($file));
        } catch (SubscriptionRefusedException $refused) {
            self::assertSame('no_list', $refused->reason->value);
        }

        self::assertLessThan(10.0, $worked() - $begun);
    }

    /** @return iterable<string, array{string}> */
    public static function craftedLists(): iterable
    {
        $filled = static function (string $part, string $head = '<opml><body>', string $tail = ''): array {
            $times = intdiv(4_194_304 - strlen($head . $tail), strlen($part));

            return [$head . str_repeat($part, $times) . $tail];
        };
        yield 'brackets' => $filled('<');
        yield 'tags without an end' => $filled('<a "');
        yield 'small tags' => $filled('</>');
        yield 'declarations' => $filled('<!>');
        yield 'nested groups' => $filled('<outline a="">');
        yield 'a long name' => $filled('a:', '<opml><');
        yield 'attributes' => $filled(' a=""', '<opml><outline xmlUrl="a"', '/>');
        yield 'attributes without an end' => $filled(' a=""', '<opml><outline xmlUrl="a"');
        yield 'attributes without a value' => $filled(' xmlurl ', '<opml><outline', '>');
        yield 'brackets in a text' => $filled('>', '<opml><outline xmlUrl="a" text="', '"/>');
        yield 'entities' => $filled('&amp;', '<opml><outline xmlUrl="a" text="', '"/>');
        yield 'addresses in a text' => $filled('a:b@', '<opml><outline xmlUrl="a" text="', '"/>');
    }

    public function testWhatIsWrittenIsReadAgain(): void
    {
        $podcasts = [
            new ListedPodcast('Fyret & "tågen" <1> 🌊', 'https://media.baander.app/fyret.xml?key=a&b=%22'),
            new ListedPodcast("Ove's kaj", 'https://media.baander.app/kaj.xml'),
        ];

        $file = new OpmlFile()->write($podcasts);

        self::assertEquals($podcasts, new OpmlFile()->read($file));
        self::assertStringStartsWith("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<opml version=\"2.0\">", $file);
        self::assertStringContainsString('<outline type="rss" text="Ove', $file);
    }

    /**
     * @param list<ListedPodcast> $podcasts
     *
     * @return array<string, string>
     */
    private static function named(array $podcasts): array
    {
        return array_column($podcasts, 'name', 'address');
    }
}
