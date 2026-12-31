<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Comic;

use App\Transcode\Infrastructure\Comic\ComicEntries;
use App\Transcode\Infrastructure\Comic\ComicEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComicEntriesTest extends TestCase
{
    /** @param list<string> $names in the order in which a reader of comics turns the pages */
    #[DataProvider('orders')]
    public function testThePagesStandInTheOrderOfTheirNamesWithNumbersComparedAsNumbers(array $names): void
    {
        $shuffled = $names;
        mt_srand(7);
        shuffle($shuffled);

        self::assertSame($names, self::pages($shuffled));
        self::assertSame($names, array_reverse($names) |> self::pages(...));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function orders(): iterable
    {
        yield 'numbers of any length' => [['1.jpg', '2.jpg', '10.jpg', '100.jpg']];
        yield 'numbers with zeros in front' => [['p000.jpg', 'p001.jpg', 'p9.jpg', 'p010.jpg', 'p099.jpg', 'p100.jpg']];
        yield 'numbers beyond an integer' => [['1.jpg', '99999999999999999998.jpg', '99999999999999999999.jpg']];
        yield 'a letter behind the number' => [['12.jpg', '12a.jpg', '12b.jpg', '13.jpg']];
        yield 'two pages in one picture' => [['tale 01-02.jpg', 'tale 03.jpg', 'tale 04-05.jpg', 'tale 06.jpg']];
        yield 'chapters in folders' => [['Chapter 1/1.jpg', 'Chapter 1/2.jpg', 'Chapter 2/1.jpg', 'Chapter 10/1.jpg']];
        yield 'letters of any case' => [['a1.jpg', 'A2.jpg', 'a3.jpg', 'B1.jpg']];
        yield 'names that are no UTF-8' => [["\xE6 1.jpg", "\xE6 2.jpg", "\xE6 10.jpg"]];
    }

    public function testOnlyPicturesArePagesAndHiddenOnesAreNot(): void
    {
        $pictures = ['01.JPG', '02.jpeg', '03.png', '04.webp', '05.gif', '06.avif', '07.bmp', '08.tif', '09.tiff', '10.jxl', '11.jpe', '12.jfif'];
        $others = ['Thumbs.db', 'readme.txt', '.hidden.jpg', 'tale/.cover.jpg', '__MACOSX/tale/._01.jpg', 'tale.jpg.exe', 'ComicInfo.xml', 'jpg'];

        self::assertSame($pictures, self::pages([...$others, ...$pictures]));
    }

    public function testAFolderOfWindowsIsAFolder(): void
    {
        self::assertSame(['tale/2.jpg', 'tale/10.jpg'], self::pages(['tale\\10.jpg', 'tale\\2.jpg']));
    }

    public function testWhatAComicSaysOfItselfStandsNearestToTheTop(): void
    {
        $entries = ComicEntries::read(self::listed(['1.jpg', 'extras/deep/ComicInfo.xml', 'tale/comicinfo.XML', 'notComicInfo.xml']));

        self::assertSame([2, 'tale/comicinfo.XML'], [$entries->info?->number, $entries->info?->name]);
        self::assertNull(ComicEntries::read('')->info);
    }

    public function testAnEntryKeepsItsNumberInTheArchiveAndItsSize(): void
    {
        $entries = ComicEntries::read("3 1200 " . bin2hex('2.jpg') . "\n7 -1 " . bin2hex('1.jpg') . "\n");

        self::assertEquals([new ComicEntry(7, null, '1.jpg'), new ComicEntry(3, 1200, '2.jpg')], $entries->pages);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function pages(array $names): array
    {
        return array_map(static fn(ComicEntry $entry): string => $entry->name, ComicEntries::read(self::listed($names))->pages);
    }

    /** @param list<string> $names */
    private static function listed(array $names): string
    {
        $lines = array_map(static fn(int $number, string $name): string => $number . ' 1 ' . bin2hex($name) . "\n", array_keys($names), $names);

        return implode('', $lines);
    }
}
