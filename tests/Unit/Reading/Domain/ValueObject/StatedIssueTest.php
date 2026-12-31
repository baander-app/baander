<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\IssueDate;
use App\Reading\Domain\ValueObject\StatedIssue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatedIssueTest extends TestCase
{
    public function testStoredFormRestoresTheSameStatement(): void
    {
        foreach ([
            new StatedIssue('Sample Tales', '12.5', 2016, 'The Return', IssueDate::month(2019, 3), rightToLeft: true),
            new StatedIssue(number: '0', year: 2019, isChapter: true),
            new StatedIssue(),
        ] as $stated) {
            $stored = json_decode(json_encode($stated->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

            self::assertNotSame([], $stored);
            self::assertEquals($stated, StatedIssue::fromStored($stored));
        }
    }

    #[DataProvider('forms')]
    public function testANumberHasOneFormHoweverItIsWritten(string $written, string $number): void
    {
        self::assertSame($number, new StatedIssue(number: $written)->number);
    }

    /** @return iterable<string, array{string, string}> */
    public static function forms(): iterable
    {
        yield 'zeros in front' => ['012', '12'];
        yield 'zeros alone' => ['000', '0'];
        yield 'a half' => ['012.5', '12.5'];
        yield 'a comma' => ['1,5', '1.5'];
        yield 'a zero behind the point' => ['12.0', '12'];
        yield 'a zero behind the comma' => ['12,0', '12'];
        yield 'more behind the point' => ['1.05', '1.05'];
        yield 'a sign' => ['#4', '4'];
        yield 'a sign and zeros' => ['# 004', '4'];
        yield 'of a limited series' => ['12/24', '12'];
        yield 'of a limited series, in words' => ['02 of 6', '2'];
        yield 'a variant' => ['01A', '1A'];
        yield 'a letter in front' => ['B01', 'B01'];
        yield 'below zero' => ['-1', '-1'];
    }

    public function testADateDoesNotStandBesideAnotherYear(): void
    {
        $march = IssueDate::month(2019, 3);

        $dated = new StatedIssue(date: $march)->completedFrom(new StatedIssue(number: '12', year: 2018));
        self::assertEquals(new StatedIssue(number: '12', date: $march), $dated);
        $counted = new StatedIssue(number: '12', year: 2018)->completedFrom(new StatedIssue(date: $march));
        self::assertEquals(new StatedIssue(number: '12', year: 2018), $counted);
        $day = new StatedIssue(date: $march)->completedFrom(new StatedIssue(date: IssueDate::day(2019, 3, 17)));
        self::assertEquals(new StatedIssue(date: IssueDate::day(2019, 3, 17)), $day, 'A day of the month completes it.');
    }
}
