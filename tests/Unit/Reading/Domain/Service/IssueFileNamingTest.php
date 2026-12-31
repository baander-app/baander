<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\Service;

use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Service\ComicNameParser;
use App\Reading\Domain\Service\IssueFileNaming;
use App\Reading\Domain\Service\IssueNameParser;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueContents;
use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Reading\Domain\ValueObject\ParsedIssueName;
use App\Reading\Domain\ValueObject\StatedIssue;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The forms are those of digital releases, scans, manga volumes and chapters, and European albums, with invented
 * series in them.
 *
 * @phpstan-type Issue array{date?: string, precision?: string, number?: int, year?: int, name?: string}
 */
final class IssueFileNamingTest extends TestCase
{
    /** @param Issue $issue */
    #[DataProvider('numbers')]
    #[DataProvider('volumes')]
    #[DataProvider('chapters')]
    #[DataProvider('albums')]
    #[DataProvider('nordicWeeklies')]
    #[DataProvider('dates')]
    #[DataProvider('years')]
    #[DataProvider('numbersThatAreNotWhole')]
    #[DataProvider('titlesWithNumbers')]
    #[DataProvider('separators')]
    #[DataProvider('folders')]
    #[DataProvider('withoutAnIssue')]
    public function testReadsTheNameOfAComic(string $path, string $title, array $issue): void
    {
        self::assertNamed($title, $issue, self::naming()->of($path, null));
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function numbers(): iterable
    {
        yield 'with the year' => ['Sample Tales 012 (2019).cbz', 'Sample Tales', ['number' => 12, 'year' => 2019]];
        yield 'a sign' => ['Sample Tales #12.cbz', 'Sample Tales', ['number' => 12]];
        yield 'a digital release' => ['Sample Tales 021 (2004) (Digital) (Sample-Group).cbr', 'Sample Tales', ['number' => 21, 'year' => 2004]];
        yield 'of a limited series' => ['Sample Tales 04 (of 06) (2021) (digital) (Sample Group).cbr', 'Sample Tales', ['number' => 4, 'year' => 2021]];
        yield 'of a limited series, in one pair of brackets' => ['Sample & Tale (2 of 3).cbz', 'Sample & Tale', ['number' => 2]];
        yield 'of a limited series, without brackets' => ['Sample Tales 01 of 06 (2019).cbz', 'Sample Tales', ['number' => 1, 'year' => 2019]];
        yield 'a scan' => ['Sample Tales 058  c2c (Sample-Group).cbr', 'Sample Tales', ['number' => 58]];
        yield 'a month' => ['Sample Tales 012 (Sep 1973) c2c.cbz', 'Sample Tales', ['date' => '1973-09-01', 'precision' => 'month', 'number' => 12]];
        yield 'a month in digits' => ['Sample Tales v1 001 (1966-02) (digital).cbz', 'Sample Tales', ['date' => '1966-02-01', 'precision' => 'month', 'number' => 1]];
        yield 'a day' => ['Sample Tales 0366 [1984-04-28] (scan).cbz', 'Sample Tales', ['date' => '1984-04-28', 'precision' => 'day', 'number' => 366]];
        yield 'a day in front of the number' => ['Sample-Tales, 2021-08-04 (#02) (digital).cbz', 'Sample-Tales', ['date' => '2021-08-04', 'precision' => 'day', 'number' => 2]];
        yield 'the Danish name of a month' => ['Sample Tales 012 (17. marts 2019).cbz', 'Sample Tales', ['date' => '2019-03-17', 'precision' => 'day', 'number' => 12]];
        yield 'a story behind the sign' => ['Sample Tales #001 Den gyldne kahyt.cbr', 'Sample Tales', ['number' => 1, 'name' => 'Den gyldne kahyt']];
        yield 'a story behind a padded number' => ['Sample Tales 001 Den gyldne kahyt.cbr', 'Sample Tales', ['number' => 1, 'name' => 'Den gyldne kahyt']];
        yield 'an annual' => ['Sample Tales Annual 001 (1976) (Digital).cbr', 'Sample Tales Annual', ['number' => 1, 'year' => 1976]];
        yield 'an annual behind the volume' => ['Sample Tales v1 Annual #01 (1976).cbr', 'Sample Tales Annual', ['number' => 1, 'year' => 1976]];
        yield 'an annual that its year numbers' => ['Sample Tales Annual 2019.cbz', 'Sample Tales Annual', ['year' => 2019]];
        yield 'a number of four digits' => ['Sample Comics 1281.cbz', 'Sample Comics', ['number' => 1281]];
        yield 'number zero' => ['Sample Tales #0 (2013).cbz', 'Sample Tales', ['number' => 0, 'year' => 2013]];
        yield 'a double number' => ['Sample Tales 001-003.cbz', 'Sample Tales', ['number' => 1]];
        yield 'a number in brackets' => ['Sample Tales (001).cbz', 'Sample Tales', ['number' => 1]];
        yield 'a number in brackets beside the year' => ['Sample Tales (12) (2019).cbz', 'Sample Tales', ['number' => 12, 'year' => 2019]];
        yield 'a number in brackets in front of the story' => ['Sample Tales - (05) - The Fog.cbz', 'Sample Tales', ['number' => 5, 'name' => 'The Fog']];
        yield 'another one in brackets' => ['Sample Tales 012 (1).cbz', 'Sample Tales', ['number' => 12]];
        yield 'the Italian word' => ['Sample Tales n.3215 (2017).cbz', 'Sample Tales', ['number' => 3215, 'year' => 2017]];
        yield 'the French word' => ['Sample Tales n°1234 (1961).cbz', 'Sample Tales', ['number' => 1234, 'year' => 1961]];
        yield 'the Spanish word' => ['Sample Tales nº 12.cbz', 'Sample Tales', ['number' => 12]];
        yield 'an unclosed bracket' => ['Sample Tales #3 The Return (scan.cbz', 'Sample Tales', ['number' => 3, 'name' => 'The Return']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function volumes(): iterable
    {
        yield 'volume without a number' => ['Sample Tales v01 (2003).cbz', 'Sample Tales', ['number' => 1, 'year' => 2003]];
        yield 'in words' => ['Sample Tales - Volume 14 (F).cbz', 'Sample Tales', ['number' => 14]];
        yield 'in brackets' => ['Sample Tales [Volume 11].cbz', 'Sample Tales', ['number' => 11]];
        yield 'with a story' => ['Sample Tales v11 - The Return (2008) (Digital).cbz', 'Sample Tales', ['number' => 11, 'year' => 2008, 'name' => 'The Return']];
        yield 'two volumes' => ['Sample Tales v16-17 (Digital).cbz', 'Sample Tales', ['number' => 16]];
        yield 'beside a number' => ['Sample Tales v2 012 (2012).cbz', 'Sample Tales, Vol. 2', ['number' => 12, 'year' => 2012]];
        yield 'beside a sign' => ['Sample Tales vol. 2 #2.cbz', 'Sample Tales, Vol. 2', ['number' => 2]];
        yield 'the first one adds nothing' => ['Sample Tales v1 #002 (1942).cbz', 'Sample Tales', ['number' => 2, 'year' => 1942]];
        yield 'of four digits is a year' => ['Sample Tales V2016 #57 (December, 2019).cbz', 'Sample Tales (2016)', ['date' => '2019-12-01', 'precision' => 'month', 'number' => 57]];
        yield 'a year in front of the number' => ['Sample Tales (2016) 012 (2019).cbz', 'Sample Tales (2016)', ['number' => 12, 'year' => 2019]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function chapters(): iterable
    {
        yield 'a chapter' => ['Sample Tales - Chapter 054 I Prayed at the Shrine.cbz', 'Sample Tales', ['number' => 54, 'name' => 'I Prayed at the Shrine']];
        yield 'of a volume, which is no title' => ['Sample Tales - Vol 11 Chapter 050 Save Me.cbz', 'Sample Tales', ['number' => 50, 'name' => 'Save Me']];
        yield 'in one letter each' => ['Sample Tales - c003 (v02) [Full Color].cbz', 'Sample Tales', ['number' => 3]];
        yield 'an episode' => ['Sample Tales - Ep. 014 - Moving In.cbz', 'Sample Tales', ['number' => 14, 'name' => 'Moving In']];
        yield 'behind the group' => ['[Sample Scans]_Sample_Tales_Ch05_The_Return.cbz', 'Sample Tales', ['number' => 5, 'name' => 'The Return']];
        yield 'several chapters' => ['Sample Tales c001-008 (v01) [Sample Scans].cbz', 'Sample Tales', ['number' => 1]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function albums(): iterable
    {
        yield 'number, dash, story' => ['Sofus 05 - Den blå lygte.cbz', 'Sofus', ['number' => 5, 'name' => 'Den blå lygte']];
        yield 'without a zero in front' => ['Sofus 5 - Den blå lygte (1936) (Carlsen).cbz', 'Sofus', ['number' => 5, 'year' => 1936, 'name' => 'Den blå lygte']];
        yield 'between dashes' => ['Sofus - 05 - Den blå lygte.cbz', 'Sofus', ['number' => 5, 'name' => 'Den blå lygte']];
        yield 'a point behind the number' => ['Sofus - 05. Den blå lygte.cbz', 'Sofus', ['number' => 5, 'name' => 'Den blå lygte']];
        yield 'French' => ["Sofus et Bill T3 - L'oeuvre au rouge (Ghita & Ove).cbz", 'Sofus et Bill', ['number' => 3, 'name' => "L'oeuvre au rouge"]];
        yield 'French, in full' => ['Sofus_Tome_2.cbz', 'Sofus', ['number' => 2]];
        yield 'Danish' => ['Sofus bind 1 - Ulven er løs.cbz', 'Sofus', ['number' => 1, 'name' => 'Ulven er løs']];
        yield 'German' => ['Sofus - Band 05 - Der Wolf.cbz', 'Sofus', ['number' => 5, 'name' => 'Der Wolf']];
        yield 'a number in the story' => ['Sofus 05 - Area 51.cbz', 'Sofus', ['number' => 5, 'name' => 'Area 51']];
        yield 'a volume in the story' => ['Sofus 05 - Skatten, bind 2.cbz', 'Sofus', ['number' => 5, 'name' => 'Skatten, bind 2']];
        yield 'a volume in the story behind the sign' => ['Sofus #5 Skatten Vol. 2.cbz', 'Sofus', ['number' => 5, 'name' => 'Skatten Vol. 2']];
        yield 'a part in the story' => ['Sofus 05 - Skatten Del 2.cbz', 'Sofus', ['number' => 5, 'name' => 'Skatten Del 2']];
        yield 'letters that are written in two signs' => ["Sofus 05 - Den bla\u{30A} lygte.cbz", 'Sofus', ['number' => 5, 'name' => 'Den blå lygte']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function nordicWeeklies(): iterable
    {
        $issue = ['number' => 35, 'year' => 1995];
        yield 'year and number' => ['Rasmus Rap & Co. 1995 nr. 35.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'number and year' => ['Rasmus Rap & Co. - Nr. 35 - 1995.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'in digits' => ['Rasmus Rap & Co. 1995-35.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'in digits, the number first' => ['Rasmus Rap & Co. 35-1995.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'the word for an issue' => ['Rasmus Rap & Co. hæfte 35 1995.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'year and week' => ['Rasmus Rap & Co. 1995 uge 35.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'year and week between dashes' => ['Rasmus Rap & Co. - 1995 - uge 35.cbz', 'Rasmus Rap & Co.', $issue];
        yield 'week and year' => ['Rasmus.Rap.Uge.35.1995.DANiSH.cbz', 'Rasmus Rap', $issue];
        yield 'a week alone' => ['Rasmus Rap KW 35.cbz', 'Rasmus Rap', ['number' => 35]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function dates(): iterable
    {
        $may = ['date' => '2019-05-01', 'precision' => 'month'];
        $day = ['date' => '2019-05-12', 'precision' => 'day'];
        yield 'a month without brackets' => ['Sample Tales Maj 2019.cbz', 'Sample Tales', $may];
        yield 'a month and remarks' => ['Sample Tales, May 2019 (Digital).cbz', 'Sample Tales', $may];
        yield 'a scene release with a month' => ['Sample.Tales.Maj.2019.DANiSH.WEB-DL.CBZ-GROUP.cbz', 'Sample Tales', $may];
        yield 'a day in digits without brackets' => ['Sample Tales 12.05.2019.cbz', 'Sample Tales', $day];
        yield 'a day in digits, between dots' => ['Sample.Tales.12.05.2019.cbz', 'Sample Tales', $day];
        yield 'a day with the name of its month' => ['Sample Tales 12 Maj 2019.cbz', 'Sample Tales', $day];
        yield 'a number in front of a month' => ['Sample Tales 012 - Maj 2019.cbz', 'Sample Tales', ['number' => 12, 'name' => 'Maj 2019']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function years(): iterable
    {
        yield 'without a number' => ['Sample (2021) (digital) (Sample Group).cbr', 'Sample', ['year' => 2021]];
        yield 'a span of years' => ['Sample Tales (2016-2019) (Digital).cbz', 'Sample Tales', ['year' => 2016]];
        yield 'a year is no number' => ['Sample Tales 2049.cbz', 'Sample Tales 2049', []];
        yield 'nor behind an apostrophe' => ["Sample '89 (2021).cbr", "Sample '89", ['year' => 2021]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function numbersThatAreNotWhole(): iterable
    {
        yield 'a half' => ['Sample Tales 012.5 (2019).cbz', 'Sample Tales', ['year' => 2019, 'name' => '12.5']];
        yield 'a half with a story' => ['Sample Tales 033.5 - The Return (2006).cbz', 'Sample Tales', ['year' => 2006, 'name' => '33.5 The Return']];
        yield 'one half' => ['Sample Tales #½ (1993).cbz', 'Sample Tales', ['year' => 1993, 'name' => '½']];
        yield 'a variant' => ['Sample Tales #1A (2016).cbz', 'Sample Tales', ['year' => 2016, 'name' => '1A']];
        yield 'letters behind a point' => ['Sample Tales #078.BEY (2022) (Digital).cbr', 'Sample Tales', ['year' => 2022, 'name' => '78.BEY']];
        yield 'below zero' => ['Sample Tales #-1 (1997).cbz', 'Sample Tales', ['year' => 1997, 'name' => '-1']];
        yield 'a volume and a half' => ['Sample Tales v03.5 (2019).cbz', 'Sample Tales', ['year' => 2019, 'name' => '3.5']];
        yield 'more digits than a number has' => ['Sample Tales #99999999999.cbz', 'Sample Tales', ['name' => '99999999999']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function titlesWithNumbers(): iterable
    {
        yield 'at the start' => ['52 Sample Island 012.cbz', '52 Sample Island', ['number' => 12]];
        yield 'at the end' => ['Sample 99 012 (2019).cbz', 'Sample 99', ['number' => 12, 'year' => 2019]];
        yield 'a year in the title' => ['Sample 2077 - Your Voice 04.cbz', 'Sample 2077 - Your Voice', ['number' => 4]];
        yield 'in front of a sign' => ['Sample 2029 #006 (2021).cbr', 'Sample 2029', ['number' => 6, 'year' => 2021]];
        yield 'in front of a volume' => ['Sample 009 v01 (2003).cbr', 'Sample 009', ['number' => 1, 'year' => 2003]];
        yield 'with the word for a number' => ['Sample No. 8 036 (2021).cbz', 'Sample No. 8', ['number' => 36, 'year' => 2021]];
        yield 'a part' => ['Sample Tales - Part 02 v01 (2021).cbz', 'Sample Tales - Part 02', ['number' => 1, 'year' => 2021]];
        yield 'a part that is all' => ['Sample Tales - Part 2.cbz', 'Sample Tales', ['number' => 2]];
        yield 'behind a hyphen' => ['Sample Wars - IG-88 (2021).cbz', 'Sample Wars - IG-88', ['year' => 2021]];
        yield 'an edition' => ['Sample Beyond 2.0 001 (2013).cbz', 'Sample Beyond 2.0', ['number' => 1, 'year' => 2013]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function separators(): iterable
    {
        yield 'dots' => ['Sample.Tales.012.2019.Digital.cbz', 'Sample Tales', ['number' => 12, 'year' => 2019]];
        yield 'a scene release' => ['Sample.Tales.Nr.3.2019.DANiSH.RETAiL.COMiC.eBook-GROUP.cbz', 'Sample Tales', ['number' => 3, 'year' => 2019]];
        yield 'a scene release without a number' => ['Sample.2021.Digital.Comic.eBook-GROUP.cbz', 'Sample', ['year' => 2021]];
        yield 'underscores' => ['Sample_-_Tale_#020_(2021)_(digital).cbr', 'Sample - Tale', ['number' => 20, 'year' => 2021]];
        yield 'hyphens' => ['sample-tales-012.cbz', 'sample tales', ['number' => 12]];
        yield 'a long dash' => ['Sofus 05 — Den blå lygte.cbz', 'Sofus', ['number' => 5, 'name' => 'Den blå lygte']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function folders(): iterable
    {
        yield 'a number' => ['Sample Tales/012.cbz', 'Sample Tales', ['number' => 12]];
        yield 'a number of so many' => ['Comics/Sample Tales/012 (of 24).cbz', 'Sample Tales', ['number' => 12]];
        yield 'a number and a story' => ['Sofus/05 - Den blå lygte (1936).cbz', 'Sofus', ['number' => 5, 'year' => 1936, 'name' => 'Den blå lygte']];
        yield 'a volume' => ['Sample Tales/v01.cbz', 'Sample Tales', ['number' => 1]];
        yield 'the year of the series' => ['Sample Tales (2012)/012 (2013).cbz', 'Sample Tales (2012)', ['number' => 12, 'year' => 2013]];
        yield 'a folder for the volume' => ['Sample Tales/Vol. 2/012.cbz', 'Sample Tales, Vol. 2', ['number' => 12]];
        yield 'a folder for the year' => ['Sample Tales/2019/012.cbz', 'Sample Tales', ['number' => 12, 'year' => 2019]];
        yield 'a title of digits' => ['52/012.cbz', '52', ['number' => 12]];
        yield 'none is needed' => ['Downloads/Sample Tales 012.cbz', 'Sample Tales', ['number' => 12]];
        yield 'the folder of the library is no title' => ['05 - Den blå lygte (1936).cbz', 'Den blå lygte', ['number' => 5, 'year' => 1936]];
        yield 'a number alone there' => ['012.cbz', '012', []];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function withoutAnIssue(): iterable
    {
        yield 'a title' => ['Sample & Tale - King of the Hill.cbz', 'Sample & Tale - King of the Hill', []];
        yield 'an annual without a number' => ['Sample Tales Annual.cbz', 'Sample Tales Annual', []];
        yield 'brackets alone' => ['().cbz', '()', []];
        yield 'spaces alone' => [' .cbz', ' .cbz', []];
        yield 'a story that nobody can see' => ["Sample Tales 012 - \u{200B}.cbz", 'Sample Tales', ['number' => 12]];
        yield 'control characters' => ["Sample\x1FTales\x01012.cbz", 'Sample Tales', ['number' => 12]];
        yield 'bytes that are no text' => ["Sample\xFFTales 012.cbz", 'Sample?Tales', ['number' => 12]];
    }

    /** @param Issue $issue */
    #[DataProvider('statements')]
    public function testWhatAComicSaysOfItselfWinsFieldByField(string $path, StatedIssue $stated, string $title, array $issue): void
    {
        self::assertNamed($title, $issue, self::naming()->of($path, $stated));
    }

    /** @return iterable<string, array{string, StatedIssue, string, Issue}> */
    public static function statements(): iterable
    {
        $file = 'Smaple Tales 011 (2018).cbz';
        yield 'everything' => [
            $file,
            new StatedIssue('Sample Tales', '12', 2016, 'The Return', IssueDate::month(2019, 3)),
            'Sample Tales (2016)',
            ['date' => '2019-03-01', 'precision' => 'month', 'number' => 12, 'name' => 'The Return'],
        ];
        yield 'the series alone' => [$file, new StatedIssue(series: 'Sample Tales'), 'Sample Tales', ['number' => 11, 'year' => 2018]];
        yield 'the number alone' => [$file, new StatedIssue(number: '012'), 'Smaple Tales', ['number' => 12, 'year' => 2018]];
        yield 'the year alone' => [$file, new StatedIssue(year: 2019), 'Smaple Tales', ['number' => 11, 'year' => 2019]];
        yield 'the year of the month in the name' => [
            'Sample Tales 012 (2019-03).cbz',
            new StatedIssue(year: 2019),
            'Sample Tales',
            ['date' => '2019-03-01', 'precision' => 'month', 'number' => 12],
        ];
        yield 'another year than that of the month' => ['Sample Tales 012 (2018-03).cbz', new StatedIssue(year: 2019), 'Sample Tales', ['number' => 12, 'year' => 2019]];
        yield 'the story alone' => [$file, new StatedIssue(name: 'The Return'), 'Smaple Tales', ['number' => 11, 'year' => 2018, 'name' => 'The Return']];
        yield 'a number that is not whole' => [$file, new StatedIssue(number: '11.5', name: 'The Return'), 'Smaple Tales', ['year' => 2018, 'name' => '11.5 The Return']];
        yield 'a volume beside the number of the name' => ['Sample Tales 012.cbz', new StatedIssue(volume: 2), 'Sample Tales, Vol. 2', ['number' => 12]];
        yield 'the volume that the name has for its number' => ['Sample Tales v03.cbz', new StatedIssue(volume: 3), 'Sample Tales', ['number' => 3]];
        yield 'a volume and no number anywhere' => ['Sample Tales.cbz', new StatedIssue(volume: 3), 'Sample Tales', ['number' => 3]];
        yield 'the number of a file that has the volume in its name' => ['Sample Tales v03.cbz', new StatedIssue(number: '3'), 'Sample Tales', ['number' => 3]];
        yield 'a volume that the series has already' => ['a.cbz', new StatedIssue('Sample Tales (2016)', '1', 2016), 'Sample Tales (2016)', ['number' => 1]];
        yield 'a volume that the series has in words' => ['a.cbz', new StatedIssue('Sample Tales, Vol. 2', '1', 2), 'Sample Tales, Vol. 2', ['number' => 1]];
        yield 'the volume that collects a chapter of manga' => ['a.cbz', new StatedIssue('Sample Tales', '21', 3, isChapter: true), 'Sample Tales', ['number' => 21]];
        yield 'the volume of a file that is named as a chapter' => ['Sample Tales c021 (v03).cbz', new StatedIssue('Sample Tales', '21', 3), 'Sample Tales', ['number' => 21]];
        yield 'a volume in the name of manga' => ['Sample Tales v03 021.cbz', new StatedIssue(isChapter: true), 'Sample Tales', ['number' => 21]];
    }

    /**
     * @param list<array{string, ?StatedIssue}> $files the oldest first
     * @param Issue                             $issue
     */
    #[DataProvider('issuesOfSeveralFiles')]
    public function testWhatAnyFileOfAComicStatesWinsOverTheNamesOfAll(array $files, array $issue): void
    {
        $copies = array_map(static fn (array $file): IssueCopy => IssueCopy::create(
            issueId: Uuid::v7(),
            libraryId: Uuid::v7(),
            path: '/media/' . $file[0],
            relativePath: $file[0],
            hash: 'hash',
            size: 1000,
            nameRead: true,
            contents: new IssueContents(CopyCondition::Readable, stated: $file[1]),
        ), $files);

        self::assertSame(self::fields($issue), self::naming()->designationOf(IssueKind::Comic, $copies)->toArray());
    }

    /** @return iterable<string, array{list<array{string, ?StatedIssue}>, Issue}> */
    public static function issuesOfSeveralFiles(): iterable
    {
        $tagged = new StatedIssue('Sample Tales', '12', name: 'The Long Fog', date: IssueDate::month(2019, 3));
        $issue = ['date' => '2019-03-01', 'precision' => 'month', 'number' => 12, 'name' => 'The Long Fog'];
        yield 'the younger one states it' => [[['Sample Tales 011 - Fog (2018).cbz', null], ['a.cbz', $tagged]], $issue];
        yield 'the older one states it' => [[['a.cbz', $tagged], ['Sample Tales 011 - Fog (2018).cbz', null]], $issue];
        yield 'each states a part' => [
            [['a.cbz', new StatedIssue(number: '12')], ['Sample Tales 011 (2018).cbz', new StatedIssue(name: 'The Fog', year: 2019)]],
            ['number' => 12, 'year' => 2019, 'name' => 'The Fog'],
        ];
        yield 'a name fills what none states' => [[['Sample Tales 012 (2018).cbz', null], ['a.cbz', new StatedIssue(name: 'The Fog')]], ['number' => 12, 'year' => 2018, 'name' => 'The Fog']];
        yield 'a number comes with its own year' => [[['Sample Tales (2019).cbz', null], ['Sample Tales 012 (2012).cbz', null]], ['number' => 12, 'year' => 2012]];
    }

    public function testAPdfIsNamedAsAMagazineByItsFileNameAlone(): void
    {
        self::assertNamed('Sample Comics', ['number' => 1281], self::naming()->of('Anything/Sample Comics #1281.PDF', null));
    }

    /** @param Issue $issue */
    private static function assertNamed(string $title, array $issue, ParsedIssueName $named): void
    {
        self::assertSame($title, $named->title);
        self::assertSame(self::fields($issue), $named->designation->toArray());
        self::assertSame($issue !== [], $named->hasIssue());
    }

    /**
     * @param Issue $issue
     *
     * @return array<string, int|string|null>
     */
    private static function fields(array $issue): array
    {
        return [...['date' => null, 'precision' => null, 'week' => null, 'number' => null, 'year' => null, 'name' => null], ...$issue];
    }

    private static function naming(): IssueFileNaming
    {
        $magazines = new IssueNameParser();

        return new IssueFileNaming($magazines, new ComicNameParser($magazines));
    }
}
