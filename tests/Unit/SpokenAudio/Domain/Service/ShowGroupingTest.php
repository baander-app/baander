<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\ShowGrouping;
use App\SpokenAudio\Domain\ValueObject\GroupedEpisode;
use App\SpokenAudio\Domain\ValueObject\GroupedShow;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ShowGroupingTest extends TestCase
{
    public function testAFolderOfDatedFilesIsAShowInTheOrderOfItsDates(): void
    {
        $shows = new ShowGrouping()->group([
            new SpokenAudioFile('Harbour Talk/2026-03-08-the-new-pier.mp3'),
            new SpokenAudioFile('Harbour Talk/2026-03-01-the-old-pier.mp3'),
        ]);

        self::assertSame(['Harbour Talk'], array_column($shows, 'title'));
        self::assertSame(
            [
                ['the old pier', '2026-03-01', 'Harbour Talk/2026-03-01-the-old-pier.mp3'],
                ['the new pier', '2026-03-08', 'Harbour Talk/2026-03-08-the-new-pier.mp3'],
            ],
            array_map(
                static fn (GroupedEpisode $episode): array => [$episode->name->title, $episode->name->date?->format('Y-m-d'), $episode->file->path],
                $shows[0]->episodes,
            ),
        );
    }

    /**
     * @param list<string>                                    $paths
     * @param list<array{?string, list<array{?int, string}>}> $shows title of each show, with season and path of its episodes
     */
    #[DataProvider('folders')]
    public function testMakesAShowOfEachFolderWithItsSeasons(array $paths, array $shows): void
    {
        $files = array_map(static fn (string $path): SpokenAudioFile => new SpokenAudioFile($path), $paths);

        $found = new ShowGrouping()->group(array_reverse($files));

        self::assertSame($shows, array_map(
            static fn (GroupedShow $show): array => [
                $show->title,
                array_map(static fn (GroupedEpisode $episode): array => [$episode->name->season, $episode->file->path], $show->episodes),
            ],
            $found,
        ));
    }

    /** @return iterable<string, array{list<string>, list<array{?string, list<array{?int, string}>}>}> */
    public static function folders(): iterable
    {
        foreach (['Season 2', 'Season 02', 'S02', 'Sæson 2', '2. sæson', 'Staffel 2', 'Säsong 2', 'Sesong 2', 'Season 2 - The Coast', '2'] as $folder) {
            yield "season folder {$folder}" => [
                ["Harbour Talk/{$folder}/The Old Pier.mp3"],
                [['Harbour Talk', [[2, "Harbour Talk/{$folder}/The Old Pier.mp3"]]]],
            ];
        }
        yield 'a folder for each year' => [
            ['Harbour Talk/2025/The Old Pier.mp3', 'Harbour Talk/2026/The New Pier.mp3'],
            [['Harbour Talk', [[2025, 'Harbour Talk/2025/The Old Pier.mp3'], [2026, 'Harbour Talk/2026/The New Pier.mp3']]]],
        ];
        yield 'seasons beside loose episodes' => [
            ['Harbour Talk/Trailer.mp3', 'Harbour Talk/Season 1/Episode 2.mp3', 'Harbour Talk/Season 1/Episode 10.mp3', 'Harbour Talk/Season 2/Episode 1.mp3'],
            [['Harbour Talk', [
                [null, 'Harbour Talk/Trailer.mp3'],
                [1, 'Harbour Talk/Season 1/Episode 2.mp3'],
                [1, 'Harbour Talk/Season 1/Episode 10.mp3'],
                [2, 'Harbour Talk/Season 2/Episode 1.mp3'],
            ]]],
        ];
        yield 'two shows of one network' => [
            ['Coast Radio/Harbour Talk/The Old Pier.mp3', 'Coast Radio/Sea Notes/The New Pier.mp3'],
            [
                ['Harbour Talk', [[null, 'Coast Radio/Harbour Talk/The Old Pier.mp3']]],
                ['Sea Notes', [[null, 'Coast Radio/Sea Notes/The New Pier.mp3']]],
            ],
        ];
        yield 'a show that is named by a year' => [
            ['1984/The Old Pier.mp3'],
            [['1984', [[null, '1984/The Old Pier.mp3']]]],
        ];
        yield 'episodes in the root of the library' => [
            ['The Old Pier.mp3'],
            [[null, [[null, 'The Old Pier.mp3']]]],
        ];
    }

    /** @param list<string> $names of the episodes, oldest first */
    #[TestWith([['2026-03-01 - Episode 2', '2026-03-08 - Episode 1']], 'by date when every episode has one')]
    #[TestWith([['Episode 1', '2026-03-08 - Episode 2', 'Episode 10']], 'by number when an episode has no date')]
    public function testOrdersTheEpisodesOfAShow(array $names): void
    {
        $files = array_map(static fn (string $name): SpokenAudioFile => new SpokenAudioFile("Harbour Talk/{$name}.mp3"), $names);

        foreach ([$files, array_reverse($files)] as $found) {
            self::assertSame($files, array_column(new ShowGrouping()->group($found)[0]->episodes, 'file'));
        }
    }

    public function testAWholeDayInTheTagOrdersBeforeTheNameDoes(): void
    {
        $show = new ShowGrouping()->group([
            new SpokenAudioFile('Harbour Talk/A New Pier.mp3', date: '2026-03-08'),
            new SpokenAudioFile('Harbour Talk/2026-03-05 - Landing.mp3', date: '2026'),
            new SpokenAudioFile('Harbour Talk/2026-03-09 - The Old Pier.mp3', date: '2026-03-01T06:00:00Z'),
        ])[0];

        self::assertSame(
            ['The Old Pier', 'Landing', 'A New Pier'],
            array_map(static fn (GroupedEpisode $episode): string => $episode->name->title, $show->episodes),
        );
    }
}
