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

    /** @param array<string, string> $expected the names by the addresses */
    #[DataProvider('lists')]
    public function testTheListsOfOtherProgramsAreRead(string $file, array $expected): void
    {
        self::assertSame($expected, self::named(new OpmlFile()->read($file)));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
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
        yield 'that breaks off' => [substr($list(self::MOLE . $entry), 0, -60), $mole];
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
        yield 'entities that grow' => ['no_list', '<!DOCTYPE opml [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;">]>' . $list('<outline text="&b;" xmlUrl="a"/>')];
        yield 'an entity that reads a file' => ['no_list', '<!DOCTYPE opml [<!ENTITY a SYSTEM "file:///etc/hostname">]>' . $list('<outline text="&a;" xmlUrl="a"/>')];
        yield 'too many podcasts' => ['list_too_long', $list(str_repeat(self::MOLE, 1001))];
        yield 'too large a file' => ['list_too_large', str_pad($list(self::MOLE), 4_194_305)];
    }

    /** libxml compares each of them with all others. */
    #[DataProvider('encodings')]
    public function testATagWithManyAttributesEndsTheList(string $encoding, string $end): void
    {
        $tag = '<outline';
        for ($number = 0; $number < 120_000; ++$number) {
            $tag .= " a{$number}=\"\u{2222}\"";
        }
        $file = '<opml><body>' . self::MOLE . $tag . $end;
        $worked = static fn (): float => getrusage() |> (static fn (array $use): float => $use['ru_utime.tv_sec'] + $use['ru_utime.tv_usec'] / 1e6);

        $begun = $worked();
        $podcasts = new OpmlFile()->read(mb_convert_encoding($file, $encoding, 'UTF-8'));

        self::assertCount(1, $podcasts);
        self::assertLessThan(2.0, $worked() - $begun);
    }

    /** @return iterable<string, array{string, string}> */
    public static function encodings(): iterable
    {
        $rest = '/>' . self::MOLE . '</body></opml>';
        yield 'in UTF-8' => ['UTF-8', $rest];
        yield 'in UTF-16' => ['UTF-16LE', $rest];
        yield 'in a tag without an end' => ['UTF-8', ''];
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
