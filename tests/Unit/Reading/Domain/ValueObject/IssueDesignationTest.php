<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueDesignation;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IssueDesignationTest extends TestCase
{
    public function testStoredFormRestoresTheSameDesignation(): void
    {
        $stored = ['date' => '2026-12-19', 'precision' => 'day', 'week' => 52, 'number' => 51, 'year' => 2026];
        $designation = IssueDesignation::fromStored(...$stored);

        self::assertSame($stored, $designation->toArray());
        self::assertTrue($designation->equals(new IssueDesignation(IssueDate::day(2026, 12, 19), 52, 51, 2026)));
        self::assertFalse($designation->isEmpty());
        self::assertTrue(IssueDesignation::fromStored(null, null, null, null, null)->isEmpty());
    }

    public function testAMonthDiffersFromItsFirstDay(): void
    {
        $month = new IssueDesignation(IssueDate::month(2027, 1));

        self::assertSame('2027-01-01', $month->toArray()['date']);
        self::assertFalse($month->equals(new IssueDesignation(IssueDate::day(2027, 1, 1))));
        self::assertFalse($month->equals(new IssueDesignation()));
    }

    #[DataProvider('invalidStoredValues')]
    public function testRefusesInvalidValues(?string $date, ?string $precision, ?int $week, ?int $number, ?int $year): void
    {
        $this->expectException(InvalidArgumentException::class);

        IssueDesignation::fromStored($date, $precision, $week, $number, $year);
    }

    /** @return iterable<string, array{?string, ?string, ?int, ?int, ?int}> */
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
    }

    /**
     * @param list<IssueDesignation> $newestFirst
     */
    #[DataProvider('orders')]
    public function testSortKeyOrdersTheIssuesOfOneTitle(array $newestFirst): void
    {
        $sorted = array_reverse($newestFirst);
        usort($sorted, self::newestFirst(...));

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

        self::assertSame('2026-12-19', $dated->sortKey()->date?->format('Y-m-d'));
        self::assertNull($dated->sortKey()->number);
        self::assertSame('2026-12-21', $monthly->sortKey()->date?->format('Y-m-d'));
    }

    /** ORDER BY sort_date DESC NULLS LAST, sort_number DESC NULLS FIRST */
    private static function newestFirst(IssueDesignation $a, IssueDesignation $b): int
    {
        $left = $a->sortKey();
        $right = $b->sortKey();

        return [$right->date !== null, $right->date, $right->number === null, $right->number]
            <=> [$left->date !== null, $left->date, $left->number === null, $left->number];
    }
}
