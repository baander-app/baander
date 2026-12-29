<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\PlayingOrder;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlayingOrderTest extends TestCase
{
    /** @param list<SpokenAudioFile> $files in the order in which they play */
    #[DataProvider('books')]
    public function testPutsTheFilesOfABookInOrder(array $files): void
    {
        $byName = $files;
        usort($byName, static fn (SpokenAudioFile $a, SpokenAudioFile $b): int => $a->path <=> $b->path);

        foreach ([$byName, array_reverse($byName)] as $found) {
            self::assertSame(self::paths($files), self::paths(new PlayingOrder()->of($found)));
        }
    }

    /** @return iterable<string, array{list<SpokenAudioFile>}> */
    public static function books(): iterable
    {
        yield 'numbers in names, not their digits' => [
            array_map(static fn (int $part): SpokenAudioFile => new SpokenAudioFile("Part {$part}.mp3"), range(1, 12)),
        ];
        yield 'names that pad only some numbers' => [[
            new SpokenAudioFile('1.mp3'),
            new SpokenAudioFile('02.mp3'),
            new SpokenAudioFile('10.mp3'),
        ]];
        yield 'number behind a chapter title' => [[
            new SpokenAudioFile('Winter 01.mp3'),
            new SpokenAudioFile('Arrival 02.mp3'),
        ]];
        yield 'track tags, against the names' => [[
            new SpokenAudioFile('Winter.mp3', track: 1),
            new SpokenAudioFile('Arrival.mp3', track: 2),
            new SpokenAudioFile('Landing.mp3', track: 10),
        ]];
        yield 'disc and track tags' => [[
            new SpokenAudioFile('b.mp3', track: 1, disc: 1),
            new SpokenAudioFile('d.mp3', track: 2, disc: 1),
            new SpokenAudioFile('a.mp3', track: 1, disc: 2),
            new SpokenAudioFile('c.mp3', track: 2, disc: 2),
        ]];
        yield 'disc tags on some files do not count' => [[
            new SpokenAudioFile('d.mp3', track: 1),
            new SpokenAudioFile('c.mp3', track: 2, disc: 2),
            new SpokenAudioFile('b.mp3', track: 3, disc: 1),
            new SpokenAudioFile('a.mp3', track: 4),
        ]];
        yield 'tracks that start again in each disc folder' => [[
            new SpokenAudioFile('Title/CD 2/b.mp3', track: 1),
            new SpokenAudioFile('Title/CD 2/a.mp3', track: 2),
            new SpokenAudioFile('Title/CD 10/d.mp3', track: 1),
            new SpokenAudioFile('Title/CD 10/c.mp3', track: 2),
        ]];
        yield 'the same disc tag in every disc folder' => [[
            new SpokenAudioFile('Title/CD1/b.mp3', track: 1, disc: 1),
            new SpokenAudioFile('Title/CD1/a.mp3', track: 2, disc: 1),
            new SpokenAudioFile('Title/CD2/d.mp3', track: 1, disc: 1),
            new SpokenAudioFile('Title/CD2/c.mp3', track: 2, disc: 1),
        ]];
        yield 'tracks that run on through the disc folders' => [[
            new SpokenAudioFile('Title/CD1/b.mp3', track: 1),
            new SpokenAudioFile('Title/CD1/a.mp3', track: 2),
            new SpokenAudioFile('Title/CD2/d.mp3', track: 3),
            new SpokenAudioFile('Title/CD2/c.mp3', track: 4),
        ]];
        yield 'one track tag for every file' => [[
            new SpokenAudioFile('Part 1.mp3', track: 1),
            new SpokenAudioFile('Part 2.mp3', track: 1),
            new SpokenAudioFile('Part 10.mp3', track: 1),
        ]];
        yield 'a file without a track tag among numbered names' => [[
            new SpokenAudioFile('01 Winter.mp3', track: 1),
            new SpokenAudioFile('02 Arrival.mp3'),
            new SpokenAudioFile('03 Landing.mp3', track: 3),
        ]];
        yield 'a file that nothing numbers comes last' => [[
            new SpokenAudioFile('Winter.mp3', track: 1),
            new SpokenAudioFile('Landing.mp3', track: 2),
            new SpokenAudioFile('Arrival.mp3'),
        ]];
        yield 'no numbers at all' => [[
            new SpokenAudioFile('Arrival.mp3'),
            new SpokenAudioFile('landing.mp3'),
            new SpokenAudioFile('Winter.mp3'),
        ]];
    }

    /**
     * @param list<SpokenAudioFile> $files
     *
     * @return list<string>
     */
    private static function paths(array $files): array
    {
        return array_column($files, 'path');
    }
}
