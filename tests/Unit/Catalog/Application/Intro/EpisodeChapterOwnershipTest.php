<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Intro;

use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use PHPUnit\Framework\TestCase;

final class EpisodeChapterOwnershipTest extends TestCase
{
    public function testEpisodeHeadingsResolveIdentityRegardlessOfLinkOrder(): void
    {
        $episodes = [
            ['episodeId' => 'second', 'seasonNumber' => 1, 'episodeNumber' => 2],
            ['episodeId' => 'first', 'seasonNumber' => 1, 'episodeNumber' => 1],
        ];
        $chapters = [
            ['title' => 'S01E01', 'start' => 0.0, 'end' => 10.0],
            ['title' => 'S01E02', 'start' => 80.0, 'end' => 90.0],
            ['title' => 'Opening', 'start' => 90.0, 'end' => 120.0],
        ];
        self::assertSame([
            ['episodeId' => 'first', 'startMs' => 0, 'endMs' => 80_000],
            ['episodeId' => 'second', 'startMs' => 80_000, 'endMs' => 180_000],
        ], new EpisodeChapterOwnership()->resolve($chapters, $episodes, 180_000));
    }

    public function testOpeningChapterAloneCannotIdentifyWhichEpisodeOwnsIt(): void
    {
        self::assertSame([], new EpisodeChapterOwnership()->resolve(
            [['title' => 'Opening', 'start' => 90.0, 'end' => 120.0]],
            self::episodes(),
            180_000,
        ));
    }

    public function testMissingDuplicateAndUnknownHeadingsAbstain(): void
    {
        $first = ['title' => 'S01E01', 'start' => 0.0, 'end' => 10.0];
        $second = ['title' => 'S01E02', 'start' => 80.0, 'end' => 90.0];
        $resolver = new EpisodeChapterOwnership();
        self::assertSame([], $resolver->resolve([$first], self::episodes(), 180_000));
        self::assertSame([], $resolver->resolve([$first, $second, $first], self::episodes(), 180_000));
        self::assertSame([], $resolver->resolve([$first, ['title' => 'S02E02', 'start' => 80.0, 'end' => 90.0]], self::episodes(), 180_000));
    }

    public function testAmbiguousNumbersOrSimultaneousEpisodeStartsAbstain(): void
    {
        $chapters = [
            ['title' => 'S01E01', 'start' => 0.0, 'end' => 10.0],
            ['title' => 'S01E02', 'start' => 0.0, 'end' => 10.0],
        ];
        self::assertSame([], new EpisodeChapterOwnership()->resolve($chapters, self::episodes(), 180_000));
        $episodes = self::episodes();
        $episodes[1]['episodeNumber'] = 1;
        self::assertSame([], new EpisodeChapterOwnership()->resolve($chapters, $episodes, 180_000));
    }

    /** @return list<array{episodeId:string,seasonNumber:int,episodeNumber:int}> */
    private static function episodes(): array
    {
        return [
            ['episodeId' => 'first', 'seasonNumber' => 1, 'episodeNumber' => 1],
            ['episodeId' => 'second', 'seasonNumber' => 1, 'episodeNumber' => 2],
        ];
    }
}
