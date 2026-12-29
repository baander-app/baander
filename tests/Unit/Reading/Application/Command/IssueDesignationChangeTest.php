<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Application\Command;

use App\Reading\Application\Command\IssueDesignationChange;
use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\IssueDesignation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** @phpstan-type Fields array{date?: ?string, week?: ?int, number?: ?int, year?: ?int} */
final class IssueDesignationChangeTest extends TestCase
{
    /** @return iterable<string, array{Fields, IssueDesignation}> */
    public static function changes(): iterable
    {
        $day = IssueDate::day(2026, 12, 19);
        yield 'nothing' => [[], new IssueDesignation($day, number: 7)];
        yield 'a field beside the others' => [['number' => 8], new IssueDesignation($day, number: 8)];
        yield 'an emptied field' => [['date' => null], new IssueDesignation(number: 7)];
        yield 'a month' => [['date' => '2027-01'], new IssueDesignation(IssueDate::month(2027, 1), number: 7)];
        yield 'a week of the date\'s year' => [['week' => 51], new IssueDesignation($day, 51, 7, 2026)];
        yield 'a week of the week year that a new day lies in' => [['date' => '2027-01-01', 'week' => 53], new IssueDesignation(IssueDate::day(2027, 1, 1), 53, 7, 2026)];
        yield 'a week of a given year' => [['week' => 1, 'year' => 2027], new IssueDesignation($day, 1, 7, 2027)];
    }

    /** @param Fields $fields */
    #[DataProvider('changes')]
    public function testItChangesTheGivenFields(array $fields, IssueDesignation $expected): void
    {
        $changed = new IssueDesignationChange($fields)->applyTo(new IssueDesignation(IssueDate::day(2026, 12, 19), number: 7));

        self::assertSame($expected->toArray(), $changed->toArray());
    }

    /** @return iterable<string, array{Fields, string}> */
    public static function impossible(): iterable
    {
        yield 'no date' => [['date' => 'December'], 'date'];
        yield 'a day that does not exist' => [['date' => '2026-02-30'], 'date'];
        yield 'a month that does not exist' => [['date' => '2026-13'], 'date'];
        yield 'a week the year does not have' => [['week' => 53, 'year' => 2027], 'week'];
        yield 'a week without a year' => [['date' => null, 'week' => 5], 'week'];
        yield 'a short year' => [['year' => 26], 'year'];
        yield 'a negative number' => [['number' => -1], 'number'];
    }

    /** @param Fields $fields */
    #[DataProvider('impossible')]
    public function testItRefusesImpossibleValuesAndSaysWhichFieldIsWrong(array $fields, string $reason): void
    {
        $this->expectExceptionObject(InvalidIssueCorrectionException::because($reason));

        new IssueDesignationChange($fields)->applyTo(new IssueDesignation(IssueDate::day(2026, 12, 19), number: 7));
    }
}
