<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity\Application\DTO;

use App\Activity\Application\DTO\SavedPlayQueue;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SavedPlayQueueTest extends TestCase
{
    /** @return iterable<string, array{string, int, list<string>, ?array{string, int, int}}> songs, current place, songs to leave out; the songs, place and position after */
    public static function leftOutSongs(): iterable
    {
        yield 'none' => ['abcb', 3, [], ['abcb', 3, 30_000]];
        yield 'one before the current song' => ['abcd', 2, ['a'], ['bcd', 1, 30_000]];
        yield 'one after the current song' => ['abcd', 2, ['d'], ['abc', 2, 30_000]];
        yield 'the current song, for the next one' => ['abcd', 1, ['b'], ['acd', 1, 0]];
        yield 'the current song and the next one' => ['abcd', 1, ['b', 'c'], ['ad', 1, 0]];
        yield 'the current song at the end, for the last one' => ['abcd', 3, ['d'], ['abc', 2, 0]];
        yield 'a repeated song before the current one' => ['babc', 3, ['b'], ['ac', 1, 30_000]];
        yield 'all' => ['ab', 0, ['a', 'b'], null];
    }

    /**
     * @param list<string>                  $leftOut
     * @param ?array{string, int, int}      $expected
     */
    #[DataProvider('leftOutSongs')]
    public function testTheCurrentSongStaysCurrentOrHandsOverToTheNextOne(string $songs, int $current, array $leftOut, ?array $expected): void
    {
        $songs = str_split($songs);
        $ids = array_map(static fn (): Uuid => new Uuid(), array_flip($songs));
        $names = array_flip(array_map(static fn (Uuid $id): string => $id->toString(), $ids));
        $queue = new SavedPlayQueue(
            array_map(static fn (string $song): Uuid => $ids[$song], $songs),
            $current,
            30_000,
            'client',
            new DateTimeImmutable('2026-12-25 04:00:00Z'),
        );

        $left = $queue->filter(static fn (Uuid $song): bool => !in_array($names[$song->toString()], $leftOut, true));

        self::assertSame($expected, $left === null ? null : [
            implode('', array_map(static fn (Uuid $song): string => $names[$song->toString()], $left->songs)), $left->current, $left->position,
        ]);
        self::assertSame($left === null ? null : 'client', $left?->client);
        self::assertEquals($left === null ? null : $queue->savedAt, $left?->savedAt);
    }
}
