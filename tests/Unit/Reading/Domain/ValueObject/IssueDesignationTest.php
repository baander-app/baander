<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueKind;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IssueDesignationTest extends TestCase
{
    public function testStoredFormRestoresTheSameDesignation(): void
    {
        $stored = ['date' => '2026-12-19', 'precision' => 'day', 'week' => 52, 'number' => 51, 'year' => 2026, 'name' => 'Ulven er løs'];
        $designation = IssueDesignation::fromStored(...$stored);

        self::assertSame($stored, $designation->toArray());
        self::assertTrue($designation->equals(new IssueDesignation(IssueDate::day(2026, 12, 19), 52, 51, 2026, 'Ulven er løs')));
        self::assertFalse($designation->isEmpty());
        self::assertTrue(IssueDesignation::fromStored(null, null, null, null, null, null)->isEmpty());
    }

    public function testAMonthDiffersFromItsFirstDay(): void
    {
        $month = new IssueDesignation(IssueDate::month(2027, 1));

        self::assertSame('2027-01-01', $month->toArray()['date']);
        self::assertFalse($month->equals(new IssueDesignation(IssueDate::day(2027, 1, 1))));
        self::assertFalse($month->equals(new IssueDesignation()));
    }

    #[DataProvider('invalidStoredValues')]
    public function testRefusesInvalidValues(?string $date, ?string $precision, ?int $week, ?int $number, ?int $year, ?string $name = null): void
    {
        $this->expectException(InvalidArgumentException::class);

        IssueDesignation::fromStored($date, $precision, $week, $number, $year, $name);
    }

    /** @return iterable<string, array{0: ?string, 1: ?string, 2: ?int, 3: ?int, 4: ?int, 5?: string}> */
    public static function invalidStoredValues(): iterable
    {
        yield 'day that does not exist' => ['2026-02-31', 'day', null, null, null];
        yield 'no ISO date' => ['17.12.2026', 'day', null, null, null];
        yield 'date without precision' => ['2026-12-17', null, null, null, null];
        yield 'precision without date' => [null, 'day', null, null, null];
        yield 'unknown precision' => ['2026-12-17', 'hour', null, null, null];
        yield 'month that does not start on its first day' => ['2026-12-17', 'month', null, null, null];
        yield 'week 0' => [null, null, 0, null, 2026];
        yield 'week 54' => [null, null, 54, null, 2026];
        yield 'week 53 of a year with 52 weeks' => [null, null, 53, null, 2027];
        yield 'week without a year' => [null, null, 52, null, null];
        yield 'negative number' => [null, null, null, -1, null];
        yield 'number beyond a 32-bit integer' => [null, null, null, 2_147_483_648, null];
        yield 'year without four digits' => [null, null, null, null, 26];
        yield 'blank name' => [null, null, null, null, null, ' '];
        yield 'name of a wide space' => [null, null, null, null, null, "\u{3000}\u{2003}"];
        yield 'name that nobody can see' => [null, null, null, null, null, "\u{200B}"];
        yield 'name with a control character' => [null, null, null, null, null, "Ulven\0er løs"];
        yield 'name of bytes that are no text' => [null, null, null, null, null, "\xFF"];
    }

    #[DataProvider('copies')]
    public function testACopyCompletesTheEmptyFields(IssueDesignation $issue, IssueDesignation $copy, IssueDesignation $completed): void
    {
        self::assertSame($completed->toArray(), $issue->completedFrom($copy)->toArray());
    }

    /** @return iterable<string, array{IssueDesignation, IssueDesignation, IssueDesignation}> */
    public static function copies(): iterable
    {
        $saturday = IssueDate::day(2026, 12, 19);

        yield 'date from the week copy' => [
            new IssueDesignation($saturday),
            new IssueDesignation(week: 52, year: 2026),
            new IssueDesignation($saturday, 52, null, 2026),
        ];
        yield 'week from the date copy' => [
            new IssueDesignation(week: 52, year: 2026),
            new IssueDesignation($saturday),
            new IssueDesignation($saturday, 52, null, 2026),
        ];
        yield 'number without a year and a week' => [
            new IssueDesignation(number: 1281),
            new IssueDesignation(week: 52, year: 2026),
            new IssueDesignation(null, 52, 1281, 2026),
        ];
        yield 'fields that are set stay' => [
            new IssueDesignation($saturday, 52, 51, 2026),
            new IssueDesignation(IssueDate::day(2026, 12, 21), 53, 52, 2026),
            new IssueDesignation($saturday, 52, 51, 2026),
        ];
        yield 'a day completes its month' => [
            new IssueDesignation(IssueDate::month(2026, 12)),
            new IssueDesignation($saturday),
            new IssueDesignation($saturday),
        ];
        yield 'a day of another month does not' => [
            new IssueDesignation(IssueDate::month(2027, 1)),
            new IssueDesignation($saturday),
            new IssueDesignation(IssueDate::month(2027, 1)),
        ];
        yield 'number 1 of the next year is no number of this one' => [
            new IssueDesignation(week: 53, year: 2026),
            new IssueDesignation(IssueDate::day(2026, 12, 28), null, 1, 2027),
            new IssueDesignation(IssueDate::day(2026, 12, 28), 53, null, 2026),
        ];
        yield 'the name of the story' => [
            new IssueDesignation(number: 12),
            new IssueDesignation(number: 12, name: 'Ulven er løs'),
            new IssueDesignation(number: 12, name: 'Ulven er løs'),
        ];
    }

    #[DataProvider('comics')]
    public function testTwoComicsDifferByTheirNumbersYearsOrStories(IssueDesignation $one, IssueDesignation $other, bool $isOther): void
    {
        self::assertSame($isOther, $one->isOtherComicThan($other));
        self::assertSame($isOther, $other->isOtherComicThan($one));
    }

    /** @return iterable<string, array{IssueDesignation, IssueDesignation, bool}> */
    public static function comics(): iterable
    {
        yield 'equal numbers of two series' => [new IssueDesignation(number: 12, year: 2012), new IssueDesignation(number: 12, year: 2019), true];
        yield 'the year of the cover and that of the sale' => [new IssueDesignation(number: 12, date: IssueDate::month(2019, 1)), new IssueDesignation(number: 12, year: 2018), false];
        yield 'one without a year' => [new IssueDesignation(number: 12, year: 2012), new IssueDesignation(number: 12), false];
        yield 'annuals' => [new IssueDesignation(year: 1995), new IssueDesignation(year: 1996), true];
        yield 'different' => [new IssueDesignation(number: 12), new IssueDesignation(number: 13), true];
        yield 'one without' => [new IssueDesignation(number: 12), new IssueDesignation(name: 'Ulven er løs'), false];
        yield 'two stories' => [new IssueDesignation(name: 'Ulven er løs'), new IssueDesignation(name: 'Tors brudefærd'), true];
        yield 'one story' => [new IssueDesignation(name: 'Ulven er løs'), new IssueDesignation(name: 'ULVEN ER LØS'), false];
        yield 'nothing known' => [new IssueDesignation(), new IssueDesignation(name: 'Ulven er løs'), false];
        yield 'a half beside a whole one' => [new IssueDesignation(number: 12), new IssueDesignation(name: '12.5 Ulven er løs'), true];
        yield 'equal halves' => [new IssueDesignation(name: '12.5 Ulven er løs'), new IssueDesignation(name: '12.5'), false];
        yield 'a variant' => [new IssueDesignation(number: 1), new IssueDesignation(name: '1A'), true];
        yield 'a letter behind a point' => [new IssueDesignation(name: '1.MU'), new IssueDesignation(name: '2.MU The Return'), true];
        yield 'halves in one sign' => [new IssueDesignation(name: '½'), new IssueDesignation(number: 1), true];
        yield 'below zero' => [new IssueDesignation(name: '-1'), new IssueDesignation(number: 1), true];
        yield 'a number in the story' => [new IssueDesignation(number: 12, name: '3rd Voyage'), new IssueDesignation(number: 12, name: '100 Days'), false];
    }

    /**
     * @param list<IssueDesignation> $newestFirst
     */
    #[DataProvider('orders')]
    public function testSortKeyOrdersTheIssuesOfOneTitle(array $newestFirst): void
    {
        $sorted = array_reverse($newestFirst);
        usort($sorted, static fn (IssueDesignation $a, IssueDesignation $b): int => self::newestFirst($a, $b));

        self::assertEquals($newestFirst, $sorted);
    }

    /** @return iterable<string, array{list<IssueDesignation>}> */
    public static function orders(): iterable
    {
        yield 'dates, weeks, months and weekly numbers' => [[
            new IssueDesignation(IssueDate::month(2027, 1)),
            new IssueDesignation(number: 53, year: 2026),
            new IssueDesignation(IssueDate::day(2026, 12, 24)),
            new IssueDesignation(week: 52, year: 2026),
            new IssueDesignation(number: 51, year: 2026),
            new IssueDesignation(IssueDate::month(2026, 12)),
            new IssueDesignation(number: 13, year: 2026),
        ]];
        yield 'weeks on either side of New Year' => [[
            new IssueDesignation(week: 1, year: 2027),
            new IssueDesignation(week: 53, year: 2026),
            new IssueDesignation(week: 52, year: 2026),
            new IssueDesignation(week: 1, year: 2026),
            new IssueDesignation(week: 52, year: 2025),
        ]];
        yield 'other numbers follow the dated issues of their year' => [[
            new IssueDesignation(number: 1, year: 2027),
            new IssueDesignation(IssueDate::day(2026, 12, 31)),
            new IssueDesignation(IssueDate::day(2026, 1, 1)),
            new IssueDesignation(week: 1, year: 2026),
            new IssueDesignation(number: 300, year: 2026),
            new IssueDesignation(number: 12, year: 2026),
            new IssueDesignation(number: 2, year: 2026),
            new IssueDesignation(number: 52, year: 2025),
        ]];
        yield 'numbers without a year follow every dated issue' => [[
            new IssueDesignation(IssueDate::day(1999, 5, 1)),
            new IssueDesignation(number: 2, year: 1999),
            new IssueDesignation(number: 1282),
            new IssueDesignation(number: 1281),
        ]];
    }

    public function testTheDateDecidesBeforeTheWeekAndTheWeekBeforeTheMonth(): void
    {
        $dated = new IssueDesignation(IssueDate::day(2026, 12, 19), 52, 51, 2026);
        $monthly = new IssueDesignation(IssueDate::month(2026, 12), 52, 51, 2026);

        self::assertSame('2026-12-19', $dated->sortKey(IssueKind::Magazine)->date?->format('Y-m-d'));
        self::assertNull($dated->sortKey(IssueKind::Magazine)->number);
        self::assertSame('2026-12-21', $monthly->sortKey(IssueKind::Magazine)->date?->format('Y-m-d'));
    }

    public function testAComicGoesByItsNumberWithinItsYearWhateverItsMonthSays(): void
    {
        $march = IssueDate::month(2019, 3);
        $newestFirst = [
            new IssueDesignation(number: 1, year: 2020),
            ...array_map(static fn (int $number): IssueDesignation => match ($number % 3) {
                0 => new IssueDesignation($march, number: $number),
                1 => new IssueDesignation(number: $number, year: 2019),
                default => new IssueDesignation(IssueDate::day(2019, 7, $number % 28 + 1), number: $number),
            }, range(60, 9)),
            new IssueDesignation(number: 61, year: 2018),
            new IssueDesignation(name: 'Ulven er løs'),
            new IssueDesignation(number: 12),
        ];
        $sorted = array_reverse($newestFirst);
        usort($sorted, static fn (IssueDesignation $a, IssueDesignation $b): int => self::newestFirst($a, $b, IssueKind::Comic));

        self::assertEquals($newestFirst, $sorted);
    }

    public function testAComicWithoutANumberGoesByItsDate(): void
    {
        self::assertSame('2019-03-01', new IssueDesignation(IssueDate::month(2019, 3), name: 'Ulven er løs')->sortKey(IssueKind::Comic)->date?->format('Y-m-d'));
    }

    /** ORDER BY sort_date DESC NULLS LAST, sort_number DESC NULLS FIRST */
    private static function newestFirst(IssueDesignation $a, IssueDesignation $b, IssueKind $kind = IssueKind::Magazine): int
    {
        $left = $a->sortKey($kind);
        $right = $b->sortKey($kind);

        return [$right->date !== null, $right->date, $right->number === null, $right->number]
            <=> [$left->date !== null, $left->date, $left->number === null, $left->number];
    }
}
