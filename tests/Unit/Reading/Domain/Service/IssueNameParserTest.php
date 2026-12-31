<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\Service;

use App\Reading\Domain\Service\IssueNameParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type Issue array{date?: string, precision?: string, week?: int, number?: int, year?: int}
 */
final class IssueNameParserTest extends TestCase
{
    /** @param Issue $issue */
    #[DataProvider('numericDates')]
    #[DataProvider('datesWithMonthName')]
    #[DataProvider('months')]
    #[DataProvider('weeks')]
    #[DataProvider('numbers')]
    #[DataProvider('severalStatements')]
    #[DataProvider('ranges')]
    #[DataProvider('titlesThatLookLikeIssues')]
    public function testReadsTheTitleAndTheIssue(string $fileName, string $title, array $issue): void
    {
        $parsed = new IssueNameParser()->parse($fileName);

        self::assertSame($title, $parsed->title);
        self::assertTrue($parsed->hasIssue());
        self::assertSame(
            [...['date' => null, 'precision' => null, 'week' => null, 'number' => null, 'year' => null, 'name' => null], ...$issue],
            $parsed->designation->toArray(),
        );
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function numericDates(): iterable
    {
        $issue = ['date' => '2026-12-17', 'precision' => 'day'];

        yield 'day first with dots' => ['The.Daily.17.12.2026.ENGLiSH.WEB.PDF-GROUP', 'The Daily', $issue];
        yield 'with the extension' => ['The.Daily.17.12.2026.ENGLiSH.WEB-DL.PDF-GROUP.pdf', 'The Daily', $issue];
        yield 'underscores' => ['The_Daily_17_12_2026.PDF', 'The Daily', $issue];
        yield 'hyphens inside the date' => ['The Daily 17-12-2026.pdf', 'The Daily', $issue];
        yield 'ISO date' => ['The Daily 2026-12-17.pdf', 'The Daily', $issue];
        yield 'ISO date in a name that hyphens separate' => ['The-Daily-2026-12-17.pdf', 'The Daily', $issue];
        yield 'date in brackets' => ['The Daily (17.12.2026) [English].pdf', 'The Daily', $issue];
        yield 'one digit' => ['The.Daily.7.2.2027.pdf', 'The Daily', ['date' => '2027-02-07', 'precision' => 'day']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function datesWithMonthName(): iterable
    {
        $issue = ['date' => '2026-12-17', 'precision' => 'day'];

        yield 'English and Danish' => ['Sample.Weekly.17.December.2026.DANiSH.WEB-DL.PDF-GROUP.pdf', 'Sample Weekly', $issue];
        yield 'after a hyphen' => ['Sample Weekly - 17 December 2026.pdf', 'Sample Weekly', $issue];
        yield 'Danish form' => ['Sample Weekly 17. december 2026.pdf', 'Sample Weekly', $issue];
        yield 'English ordinal' => ['Sample Weekly 17th December 2026.pdf', 'Sample Weekly', $issue];
        yield 'English abbreviation' => ['Sample.Weekly.17.Dec.2026.pdf', 'Sample Weekly', $issue];
        yield 'German' => ['Sample.Weekly.17.Dezember.2026.GERMAN.pdf', 'Sample Weekly', $issue];
        yield 'German abbreviation' => ['Sample.Weekly.17.Dez.2026.pdf', 'Sample Weekly', $issue];
        yield 'Norwegian' => ['Sample.Weekly.17.desember.2026.pdf', 'Sample Weekly', $issue];
        yield 'title that starts with a number' => ['9.Sample.Days.14.December.2026.DANiSH.pdf', '9 Sample Days', ['date' => '2026-12-14', 'precision' => 'day']];
        yield 'title that ends in a number' => ['Studio.54.17.December.2026.pdf', 'Studio 54', $issue];
        yield 'month first' => ['Sample Weekly - December 17, 2026.pdf', 'Sample Weekly', $issue];
        yield 'month first without a comma' => ['Sample.Weekly.December.17.2026.pdf', 'Sample Weekly', $issue];
        yield 'month first with an ordinal' => ['Sample Weekly Dec 17th 2026.pdf', 'Sample Weekly', $issue];
        yield 'month first from day to day' => ['Sample Weekly December 17-24, 2026.pdf', 'Sample Weekly', $issue];
        yield 'month first into the next year' => ['Sample Weekly December 28 - January 3, 2027.pdf', 'Sample Weekly', ['date' => '2026-12-28', 'precision' => 'day']];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function months(): iterable
    {
        foreach (['Januar', 'January', 'Januari', 'JANUAR', 'Jan'] as $month) {
            yield $month => ["Sample.Monthly.{$month}.2027.DANiSH.WEB-DL.PDF-GROUP.pdf", 'Sample Monthly', self::month('2027-01-01')];
        }
        foreach (['Marts', 'March', 'März', "Ma\u{0308}rz", 'Maerz', 'Mars', 'Mrz'] as $month) {
            yield $month => ["Sample Monthly {$month} 2027.pdf", 'Sample Monthly', self::month('2027-03-01')];
        }
        foreach (['Maj', 'May', 'Mai'] as $month) {
            yield $month => ["Sample_Monthly_{$month}_2027.pdf", 'Sample Monthly', self::month('2027-05-01')];
        }
        foreach (['Oktober', 'October', 'Okt', 'Oct'] as $month) {
            yield $month => ["Sample-Monthly-{$month}-2026.pdf", 'Sample Monthly', self::month('2026-10-01')];
        }
        yield 'month with the year in brackets' => ['Sample Monthly - Augusti (2026).pdf', 'Sample Monthly', self::month('2026-08-01')];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function weeks(): iterable
    {
        foreach (['Week', 'Uge', 'KW', 'Woche', 'Vecka', 'Uke', 'W'] as $word) {
            yield $word => ["Sample.Weekly.{$word}.52.2026.DANiSH.WEB-DL.PDF-GROUP.pdf", 'Sample Weekly', ['week' => 52, 'year' => 2026]];
        }
        yield 'word and number together' => ['Sample Weekly KW52 2026.pdf', 'Sample Weekly', ['week' => 52, 'year' => 2026]];
        yield 'ISO week' => ['Sample Weekly 2026-W52.pdf', 'Sample Weekly', ['week' => 52, 'year' => 2026]];
        yield 'year before the week' => ['Sample Weekly 2026 Uge 52.pdf', 'Sample Weekly', ['week' => 52, 'year' => 2026]];
        yield 'week 53 of a year that has it' => ['Sample.Weekly.Uge.53.2026.pdf', 'Sample Weekly', ['week' => 53, 'year' => 2026]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function numbers(): iterable
    {
        foreach (['Nr', 'No', 'Issue', 'Nummer', 'Ausgabe'] as $word) {
            yield "{$word} with year" => ["Sample.Weekly.{$word}.51.2026.DANiSH.WEB-DL.PDF-GROUP.pdf", 'Sample Weekly', ['number' => 51, 'year' => 2026]];
            yield "{$word} alone" => ["Sample.Comics.{$word}.1281.DANiSH.WEB-DL.PDF-GROUP.pdf", 'Sample Comics', ['number' => 1281]];
        }
        yield 'number like a year' => ['Sample Comics Nr. 1950.pdf', 'Sample Comics', ['number' => 1950]];
        yield 'issue number like a year, with a year' => ['Sample Comics Issue 1950 (2026).pdf', 'Sample Comics', ['number' => 1950, 'year' => 2026]];
        yield 'number sign' => ['Sample Comics #1281.pdf', 'Sample Comics', ['number' => 1281]];
        yield 'word and number sign' => ['Sample Comics Issue #12 (2026).pdf', 'Sample Comics', ['number' => 12, 'year' => 2026]];
        yield 'leading zero' => ['Sample.Monthly.Nr.01.2027.pdf', 'Sample Monthly', ['number' => 1, 'year' => 2027]];
        yield 'number with the year in brackets' => ['Sample Weekly - Nr. 51 (2026).pdf', 'Sample Weekly', ['number' => 51, 'year' => 2026]];
        yield 'year before the number' => ['Sample Weekly (2026) Nr. 51.pdf', 'Sample Weekly', ['number' => 51, 'year' => 2026]];
        yield 'hyphens' => ['Sample-Weekly-Nr-51-2026.pdf', 'Sample Weekly', ['number' => 51, 'year' => 2026]];
        yield 'the hyphen of a title among dots' => ['Sci-Fi.Sample.Nr.5.2026.pdf', 'Sci-Fi Sample', ['number' => 5, 'year' => 2026]];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function severalStatements(): iterable
    {
        yield 'number and date' => [
            'Sample Weekly Nr. 51 - 17 December 2026.pdf',
            'Sample Weekly',
            ['date' => '2026-12-17', 'precision' => 'day', 'number' => 51],
        ];
        yield 'number and numeric date' => [
            'Sample.Comics.Nr.1281.17.12.2026.pdf',
            'Sample Comics',
            ['date' => '2026-12-17', 'precision' => 'day', 'number' => 1281],
        ];
        yield 'number with year and ISO date' => [
            'Sample.Weekly.Nr.51.2026.2026-12-17.pdf',
            'Sample Weekly',
            ['date' => '2026-12-17', 'precision' => 'day', 'number' => 51, 'year' => 2026],
        ];
        yield 'number and ISO date' => [
            'Sample Weekly Nr 51 2026-12-17.pdf',
            'Sample Weekly',
            ['date' => '2026-12-17', 'precision' => 'day', 'number' => 51],
        ];
        yield 'year, number and ISO date' => [
            'Sample Weekly 2026 Nr 51 2026-12-17.pdf',
            'Sample Weekly',
            ['date' => '2026-12-17', 'precision' => 'day', 'number' => 51, 'year' => 2026],
        ];
        yield 'the first of two dates' => [
            'Sample Monthly December 2026 2026-11-19.pdf',
            'Sample Monthly',
            ['date' => '2026-12-01', 'precision' => 'month'],
        ];
        yield 'number and month' => [
            'Sample Monthly No 12 December 2026.pdf',
            'Sample Monthly',
            ['date' => '2026-12-01', 'precision' => 'month', 'number' => 12],
        ];
        yield 'month before number' => [
            'Sample.Monthly.Januar.2027.Nr.398.pdf',
            'Sample Monthly',
            ['date' => '2027-01-01', 'precision' => 'month', 'number' => 398],
        ];
        yield 'a week takes the year from the date' => [
            'Sample Weekly Uge 52 - 19 December 2026.pdf',
            'Sample Weekly',
            ['date' => '2026-12-19', 'precision' => 'day', 'week' => 52, 'year' => 2026],
        ];
        yield 'week 1 named in December belongs to the next year' => [
            'Sample Weekly Uge 1 - 28 December 2026.pdf',
            'Sample Weekly',
            ['date' => '2026-12-28', 'precision' => 'day', 'week' => 1, 'year' => 2027],
        ];
        yield 'week 53 named in January belongs to the year before' => [
            'Sample Weekly Uge 53 - 2 January 2027.pdf',
            'Sample Weekly',
            ['date' => '2027-01-02', 'precision' => 'day', 'week' => 53, 'year' => 2026],
        ];
    }

    /**
     * An issue that covers a range keeps the first number, day or month, with the year that belongs to it.
     *
     * @return iterable<string, array{string, string, Issue}>
     */
    public static function ranges(): iterable
    {
        yield 'numbers keep 51' => ['Sample.Weekly.Nr.51-52.2026.DANiSH.PDF-GROUP.pdf', 'Sample Weekly', ['number' => 51, 'year' => 2026]];
        yield 'numbers between dots keep 51' => ['Sample.Weekly.Nr.51.52.2026.pdf', 'Sample Weekly', ['number' => 51, 'year' => 2026]];
        yield 'numbers without a year keep 1281' => ['Sample Comics Nr 1281-1282.pdf', 'Sample Comics', ['number' => 1281]];
        yield 'numbers before a date keep 51' => [
            'Sample Weekly Nr 51+52 17 December 2026.pdf',
            'Sample Weekly',
            ['date' => '2026-12-17', 'precision' => 'day', 'number' => 51],
        ];
        yield 'weeks across New Year keep week 52 and 2026' => ['Sample Weekly Uge 52-1 2026-2027.pdf', 'Sample Weekly', ['week' => 52, 'year' => 2026]];
        yield 'years before the weeks keep 2026' => ['Sample Weekly 2026-2027 Uge 52-1.pdf', 'Sample Weekly', ['week' => 52, 'year' => 2026]];
        yield 'low weeks keep week 1' => ['Sample.Weekly.Uge.1-2.2027.pdf', 'Sample Weekly', ['week' => 1, 'year' => 2027]];
        yield 'days keep the 14th' => ['Sample Weekly 14-20 December 2026.pdf', 'Sample Weekly', ['date' => '2026-12-14', 'precision' => 'day']];
        yield 'days across New Year keep 28 December of the year before' => [
            'Sample Weekly 28 December - 3 January 2027.pdf',
            'Sample Weekly',
            ['date' => '2026-12-28', 'precision' => 'day'],
        ];
        yield 'full dates keep the first' => [
            'Sample Weekly 28.12.2026-03.01.2027.pdf',
            'Sample Weekly',
            ['date' => '2026-12-28', 'precision' => 'day'],
        ];
        yield 'months keep July' => ['Sample.Monthly.Juli-August.2026.pdf', 'Sample Monthly', self::month('2026-07-01')];
        yield 'months across New Year keep December of the year before' => ['Sample Monthly December-January 2027.pdf', 'Sample Monthly', self::month('2026-12-01')];
        yield 'months with both years keep December 2026' => ['Sample Monthly December-Januar 2026-2027.pdf', 'Sample Monthly', self::month('2026-12-01')];
    }

    /** @return iterable<string, array{string, string, Issue}> */
    public static function titlesThatLookLikeIssues(): iterable
    {
        $issue = ['date' => '2026-12-17', 'precision' => 'day'];

        yield 'week word before a date with month name' => ['The.Sample.Week.17.December.2026.pdf', 'The Sample Week', $issue];
        yield 'week word before a numeric date' => ['The.Sample.Week.17.12.2026.pdf', 'The Sample Week', $issue];
        yield 'number in the title' => ['The No 1 Sample Weekly 17 December 2026.pdf', 'The No 1 Sample Weekly', $issue];
        yield 'year in the title' => ['Sample.2000.Nr.5.2026.pdf', 'Sample 2000', ['number' => 5, 'year' => 2026]];
        yield 'year in the title before a range' => ['Sample.2000.Nr.51-52.2026.pdf', 'Sample 2000', ['number' => 51, 'year' => 2026]];
        yield 'tag words in the title' => ['English.Web.Magazine.Nr.5.2026.ENGLiSH.WEB.PDF-GROUP.pdf', 'English Web Magazine', ['number' => 5, 'year' => 2026]];
    }

    #[DataProvider('unreadNames')]
    public function testReportsANameWithoutAReadableIssue(string $fileName, string $title): void
    {
        $parsed = new IssueNameParser()->parse($fileName);

        self::assertFalse($parsed->hasIssue());
        self::assertSame($title, $parsed->title);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadNames(): iterable
    {
        yield 'title alone' => ['Sample Handbook.pdf', 'Sample Handbook'];
        yield 'supplier tags at the end' => ['Sample.Handbook.DANiSH.HYBRiD.MAGAZiNE.eBook-GROUP.pdf', 'Sample Handbook'];
        yield 'language in brackets' => ['Sample Handbook (English) [PDF].pdf', 'Sample Handbook'];
        yield 'tag words before the end stay' => ['English.Web.Handbook.WEB-DL.PDF-GROUP.pdf', 'English Web Handbook'];
        yield 'a hyphen of the title is no group' => ['Sample-Web-Design.pdf', 'Sample Web Design'];
        yield 'nothing but a tag word' => ['Magazine.pdf', 'Magazine'];
        yield 'day that does not exist' => ['Sample.Daily.31.02.2026.DANiSH.PDF-GROUP.pdf', 'Sample Daily 31 02 2026'];
        yield 'named day that does not exist' => ['Sample Daily 31 February 2026.pdf', 'Sample Daily 31 February 2026'];
        yield 'month that does not exist' => ['Sample.Daily.17.13.2026.pdf', 'Sample Daily 17 13 2026'];
        yield 'week 54' => ['Sample.Weekly.Week.54.2026.pdf', 'Sample Weekly Week 54 2026'];
        yield 'week 53 of a year with 52 weeks' => ['Sample.Weekly.Uge.53.2027.pdf', 'Sample Weekly Uge 53 2027'];
        yield 'week without a year' => ['Sample Weekly Uge 52.pdf', 'Sample Weekly Uge 52'];
        yield 'number without a number word' => ['Sample 1281.pdf', 'Sample 1281'];
        yield 'year alone' => ['Sample Yearbook 2026.pdf', 'Sample Yearbook 2026'];
        yield 'month name of another language' => ['Sample Mensuel Janvier 2027.pdf', 'Sample Mensuel Janvier 2027'];
        yield 'issue without a title before it' => ['2026-12-17 The Daily.pdf', '2026-12-17 The Daily'];
        yield 'bytes that are no UTF-8' => ["S\xF8ndagsbladet.pdf", 'S?ndagsbladet'];
        yield 'separators alone' => ['---.pdf', '---'];
        yield 'extension alone' => ['.pdf', '.pdf'];
        yield 'nothing but a space' => [' .pdf', '.pdf'];
        yield 'special issue of a year' => ['Sample Weekly Summer Issue 2026.pdf', 'Sample Weekly Summer Issue 2026'];
    }

    /** @return Issue */
    private static function month(string $firstDay): array
    {
        return ['date' => $firstDay, 'precision' => 'month'];
    }
}
