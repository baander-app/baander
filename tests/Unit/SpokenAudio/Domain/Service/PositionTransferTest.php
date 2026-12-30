<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\PositionTransfer;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;
use App\SpokenAudio\Domain\ValueObject\MemberPosition;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Books are capital letters and their files the small ones with a number, each file of a second. */
final class PositionTransferTest extends TestCase
{
    /**
     * @param list<MemberPosition>        $positions
     * @param array<string, list<string>> $before  the files of each book
     * @param array<string, list<string>> $after   in playing order; a file with a minus does not play
     * @param list<MemberPosition>        $changed
     * @param list<string>                $dropped
     */
    #[DataProvider('filings')]
    public function testWhereAMemberIsAfterFilesWereFiledAnew(array $positions, array $before, array $after, array $changed, array $dropped = []): void
    {
        $playing = array_map(static fn (array $files): array => array_filter($files, static fn (string $file): bool => $file[0] !== '-'), $after);

        $result = new PositionTransfer()->of(
            $positions,
            self::booksOf($before),
            self::booksOf($after),
            array_map(static fn (array $files): BookTimeline => new BookTimeline(array_fill_keys($files, 1000)), $playing),
        );

        self::assertEquals($changed, $result[0]);
        self::assertSame($dropped, array_column($result[1], 'id'));
    }

    /** @return iterable<string, array{0: list<MemberPosition>, 1: array<string, list<string>>, 2: array<string, list<string>>, 3: list<MemberPosition>, 4?: list<string>}> */
    public static function filings(): iterable
    {
        yield 'a part comes before the file' => [
            [self::started('A', 'a2', 300, 1300)], ['A' => ['a1', 'a2']], ['A' => ['new', 'a1', 'a2']],
            [self::started('A', 'a2', 300, 2300)],
        ];
        yield 'nothing about the place changes' => [
            [self::started('A', 'a2', 300, 1300)], ['A' => ['a1', 'a2']], ['A' => ['a1', 'a2', 'new']], [],
        ];
        yield 'the file is gone' => [
            [self::started('A', 'a2', 300, 1300)], ['A' => ['a1', 'a2', 'a3']], ['A' => ['a1', '-a2', 'a3']], [],
        ];
        yield 'a new part leaves a finished book finished' => [
            [self::finished('A')], ['A' => ['a1']], ['A' => ['a1', 'new']], [],
        ];
        yield 'the file goes to another book' => [
            [self::started('A', 'a2', 300, 1300)], ['A' => ['a1', 'a2']], ['A' => ['a1'], 'B' => ['a2']],
            [self::started('B', 'a2', 300, 300)],
        ];
        yield 'the file goes to a book where the member has a position' => [
            [self::started('A', 'a2', 300, 1300), self::started('B', 'b1', 100, 100, 'second')], ['A' => ['a1', 'a2'], 'B' => ['b1']], ['A' => ['a1'], 'B' => ['b1', 'a2']], [],
        ];
        yield 'a finished book loses a file' => [
            [self::finished('A')], ['A' => ['a1', 'a2']], ['A' => ['a1'], 'B' => ['a2']], [],
        ];

        $joining = ['A' => ['a1', 'a2'], 'B' => ['b1', 'b2']];
        $joined = ['A' => ['a1', 'a2', 'b1', 'b2']];
        yield 'joined: the first half finished, the second one not started' => [
            [self::finished('A')], $joining, $joined, [self::started('A', 'b1', 0, 2000)],
        ];
        yield 'joined: the first half finished, the second one started' => [
            [self::finished('A', 'first'), self::started('B', 'b2', 300, 1300, 'second')], $joining, $joined,
            [self::started('A', 'b2', 300, 3300, 'first')], ['second'],
        ];
        yield 'joined: both halves finished' => [
            [self::finished('A', 'first'), self::finished('B', 'second', '2026-12-05')], $joining, $joined,
            [self::finished('A', 'first', '2026-12-05')], ['second'],
        ];
        yield 'joined: both halves started' => [
            [self::started('A', 'a2', 300, 1300, 'first'), self::started('B', 'b1', 100, 100, 'second')], $joining, $joined, [], ['second'],
        ];
        yield 'joined: only the second half started' => [
            [self::started('B', 'b1', 100, 100)], $joining, $joined, [self::started('A', 'b1', 100, 2100)],
        ];
        yield 'joined: only the second half finished' => [
            [self::finished('B')], $joining, $joined, [new MemberPosition('id', 'member', 'A', observedAt: new DateTimeImmutable('2026-12-01'))],
        ];
        yield 'joined: the first half untouched, which is the book that goes' => [
            [self::started('A', 'a1', 100, 100)], $joining, ['A' => ['b1', 'b2', 'a1', 'a2']], [self::started('A', 'a1', 100, 2100)],
        ];
        yield 'joined: the file of the place was deleted' => [
            [new MemberPosition('id', 'member', 'B', null, 300, 1300, new DateTimeImmutable('2026-12-01'))], $joining, $joined, [self::started('A', 'b2', 300, 3300)],
        ];
        yield 'joined: the speed of the book that goes' => [
            [new MemberPosition('id', 'member', 'B', speed: new ListeningSpeed(150))], $joining, $joined, [new MemberPosition('id', 'member', 'A', speed: new ListeningSpeed(150))],
        ];
        $behindNewFile = ['A' => ['new', 'a1', 'a2', 'b1', 'b2']];
        yield 'joined behind a new file: only a speed was chosen' => [
            [new MemberPosition('id', 'member', 'A', speed: new ListeningSpeed(150))], $joining, $behindNewFile, [],
        ];
        yield 'joined behind a new file: marked as not started' => [
            [new MemberPosition('id', 'member', 'B', observedAt: new DateTimeImmutable('2026-12-01'))], $joining, $behindNewFile,
            [new MemberPosition('id', 'member', 'A', observedAt: new DateTimeImmutable('2026-12-01'))],
        ];
        yield 'joined behind a new file: the second half finished' => [
            [self::finished('B')], $joining, $behindNewFile, [self::started('A', 'a1', 0, 1000)],
        ];
        yield 'joined: members apart' => [
            [self::finished('A', 'one'), self::other(self::finished('B', 'two'))], $joining, $joined,
            [self::started('A', 'b1', 0, 2000, 'one'), self::other(new MemberPosition('two', 'member', 'A', observedAt: new DateTimeImmutable('2026-12-01')))],
        ];
        yield 'joined with a book none of whose files plays' => [
            [self::started('B', 'b1', 100, 100)], $joining, ['A' => ['a1', 'a2', '-b1', '-b2']], [self::started('A', 'b1', 100, 100)],
        ];
        yield 'a book whose files are deleted' => [
            [self::started('A', 'a1', 100, 100)], ['A' => ['a1'], 'B' => ['b1']], ['B' => ['b1']], [],
        ];
    }

    private static function started(string $book, string $file, int $offset, int $time, string $id = 'id'): MemberPosition
    {
        return new MemberPosition($id, 'member', $book, $file, $offset, $time, new DateTimeImmutable('2026-12-01'));
    }

    private static function finished(string $book, string $id = 'id', string $date = '2026-12-01'): MemberPosition
    {
        return new MemberPosition($id, 'member', $book, observedAt: new DateTimeImmutable($date), finishedAt: new DateTimeImmutable($date));
    }

    private static function other(MemberPosition $position): MemberPosition
    {
        return new MemberPosition($position->id, 'other member', $position->book, observedAt: $position->observedAt, finishedAt: $position->finishedAt);
    }

    /**
     * @param array<string, list<string>> $files
     *
     * @return array<string, string>
     */
    private static function booksOf(array $files): array
    {
        $books = [];
        foreach ($files as $book => $names) {
            foreach ($names as $name) {
                $books[ltrim($name, '-')] = $book;
            }
        }

        return $books;
    }
}
