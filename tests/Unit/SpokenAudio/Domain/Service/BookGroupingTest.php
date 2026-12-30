<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\ValueObject\GroupedBook;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The files of a case are paths, or the tags of the path that is the key.
 *
 * @phpstan-type Tags array{
 *     album?: string, artist?: string, albumArtist?: string, composer?: string, narrator?: string,
 *     track?: int, disc?: int,
 * }
 * @phpstan-type Paths array<int|string, string|Tags>
 */
final class BookGroupingTest extends TestCase
{
    /**
     * @param Paths                             $files
     * @param list<array{string, list<string>}> $books title and paths of each book
     */
    #[DataProvider('discsAndParts')]
    #[DataProvider('numberedFolders')]
    #[DataProvider('looseFiles')]
    #[DataProvider('numberedFiles')]
    #[DataProvider('recordings')]
    #[DataProvider('layoutsOfTools')]
    public function testPutsTheFilesOfEachBookTogether(array $files, array $books): void
    {
        $files = self::files($files);

        foreach ([$files, array_reverse($files)] as $found) {
            self::assertSame($books, array_map(
                static fn (GroupedBook $book): array => [$book->name->title, array_column($book->files, 'path')],
                new BookGrouping()->group($found),
            ));
        }
    }

    /** @return iterable<string, array{Paths, list<array{string, list<string>}>}> */
    public static function discsAndParts(): iterable
    {
        foreach (
            [
                'CD1', 'CD 01', 'cd-1', 'Disc 1', 'Disk 1', 'Disc 001', 'Disc 1 - Arrival', 'Disc 1 Arrival', 'CD 1 of 2',
                'Skive 1', 'Plade 1', 'Skiva 1', 'Plate 1',
                'Part 1', 'Part 1 - Arrival', 'Pt. 1', 'Del 1', '1. del', 'Teil 1', '1. Teil',
                'Chapter 1', 'Kapitel 1', 'Kapittel 1', 'Kap. 1',
            ] as $folder
        ) {
            $paths = ["Nora Ellis/The Glass Harbour/{$folder}/01.mp3", 'Nora Ellis/The Glass Harbour/' . strtr($folder, '1', '2') . '/01.mp3'];
            sort($paths);
            yield "subfolder {$folder}" => [$paths, [['The Glass Harbour', $paths]]];
        }

        yield 'one part alone' => [
            ['The Glass Harbour/Part 1/01.mp3', 'The Glass Harbour/Part 1/02.mp3'],
            [['The Glass Harbour', ['The Glass Harbour/Part 1/01.mp3', 'The Glass Harbour/Part 1/02.mp3']]],
        ];
        yield 'discs in parts' => [
            ['The Glass Harbour/Part 1/CD 1/01.mp3', 'The Glass Harbour/Part 1/CD 2/01.mp3', 'The Glass Harbour/Part 2/CD 1/01.mp3'],
            [['The Glass Harbour', [
                'The Glass Harbour/Part 1/CD 1/01.mp3',
                'The Glass Harbour/Part 1/CD 2/01.mp3',
                'The Glass Harbour/Part 2/CD 1/01.mp3',
            ]]],
        ];
        yield 'discs with an album tag each' => [
            [
                'The Glass Harbour/CD1/01.mp3' => ['album' => 'The Glass Harbour (Disc 1)'],
                'The Glass Harbour/CD2/01.mp3' => ['album' => 'The Glass Harbour (Disc 2)'],
            ],
            [['The Glass Harbour', ['The Glass Harbour/CD1/01.mp3', 'The Glass Harbour/CD2/01.mp3']]],
        ];
        yield 'a file beside the discs' => [
            ['The Glass Harbour/Preface.mp3', 'The Glass Harbour/CD1/01.mp3', 'The Glass Harbour/CD2/01.mp3'],
            [['The Glass Harbour', ['The Glass Harbour/CD1/01.mp3', 'The Glass Harbour/CD2/01.mp3', 'The Glass Harbour/Preface.mp3']]],
        ];
        yield 'another book beside the discs' => [
            [
                'Nora Ellis/CD1/01.mp3' => ['album' => 'The Glass Harbour'],
                'Nora Ellis/CD2/01.mp3' => ['album' => 'The Glass Harbour'],
                'Nora Ellis/Salt Road.m4b' => ['album' => 'Salt Road'],
            ],
            [
                ['Nora Ellis', ['Nora Ellis/CD1/01.mp3', 'Nora Ellis/CD2/01.mp3']],
                ['Salt Road', ['Nora Ellis/Salt Road.m4b']],
            ],
        ];
        yield 'a file with the album tag of the discs' => [
            [
                'Nora Ellis/CD1/01.mp3' => ['album' => 'The Glass Harbour', 'disc' => 1, 'track' => 1],
                'Nora Ellis/Preface.mp3' => ['album' => 'The Glass Harbour', 'disc' => 1, 'track' => 2],
                'Nora Ellis/Salt Road.m4b' => ['album' => 'Salt Road'],
            ],
            [
                ['Nora Ellis', ['Nora Ellis/CD1/01.mp3', 'Nora Ellis/Preface.mp3']],
                ['Salt Road', ['Nora Ellis/Salt Road.m4b']],
            ],
        ];
        yield 'a title that starts with a part word' => [
            ['Nora Ellis/Chapter 11 Harbour/01.mp3', 'Nora Ellis/Salt Road/01.mp3'],
            [
                ['Chapter 11 Harbour', ['Nora Ellis/Chapter 11 Harbour/01.mp3']],
                ['Salt Road', ['Nora Ellis/Salt Road/01.mp3']],
            ],
        ];
        yield 'bonus files in a folder of their own' => [
            [...self::numbered('Nora Ellis/The Glass Harbour/%02d.mp3', 40), ...self::numbered('Nora Ellis/The Glass Harbour/Bonus/%02d.mp3', 2)],
            [
                ['The Glass Harbour', self::numbered('Nora Ellis/The Glass Harbour/%02d.mp3', 40)],
                ['Bonus', self::numbered('Nora Ellis/The Glass Harbour/Bonus/%02d.mp3', 2)],
            ],
        ];
    }

    /** @return iterable<string, array{Paths, list<array{string, list<string>}>}> */
    public static function numberedFolders(): iterable
    {
        yield 'a title that is a year' => [
            ['Nora Ellis/1984/01.mp3', 'Nora Ellis/1984/02.mp3'],
            [['1984', ['Nora Ellis/1984/01.mp3', 'Nora Ellis/1984/02.mp3']]],
        ];
        yield 'two titles that are years' => [
            ['Nora Ellis/1984/01.mp3', 'Nora Ellis/2001/01.mp3'],
            [['1984', ['Nora Ellis/1984/01.mp3']], ['2001', ['Nora Ellis/2001/01.mp3']]],
        ];
        yield 'a book for each album tag' => [
            [
                'Nora Ellis/Tides/1/01.mp3' => ['album' => 'The Glass Harbour'],
                'Nora Ellis/Tides/2/01.mp3' => ['album' => 'Salt Road'],
                'Nora Ellis/Tides/3/01.mp3' => ['album' => 'Winter Letters'],
            ],
            [
                ['1', ['Nora Ellis/Tides/1/01.mp3']],
                ['2', ['Nora Ellis/Tides/2/01.mp3']],
                ['3', ['Nora Ellis/Tides/3/01.mp3']],
            ],
        ];
        yield 'one album tag in all of them' => [
            [
                'Nora Ellis/The Glass Harbour/1/01.mp3' => ['album' => 'The Glass Harbour'],
                'Nora Ellis/The Glass Harbour/2/01.mp3' => ['album' => 'The Glass Harbour'],
                'Nora Ellis/The Glass Harbour/10/01.mp3' => ['album' => 'The Glass Harbour'],
            ],
            [['The Glass Harbour', [
                'Nora Ellis/The Glass Harbour/1/01.mp3',
                'Nora Ellis/The Glass Harbour/2/01.mp3',
                'Nora Ellis/The Glass Harbour/10/01.mp3',
            ]]],
        ];
        yield 'no album tag in any of them' => [
            ['The Glass Harbour/01/Arrival.mp3', 'The Glass Harbour/02/Winter.mp3'],
            [['The Glass Harbour', ['The Glass Harbour/01/Arrival.mp3', 'The Glass Harbour/02/Winter.mp3']]],
        ];
        yield 'one numbered folder alone' => [
            ['Nora Ellis/7/01.mp3', 'Nora Ellis/Salt Road/01.mp3'],
            [['7', ['Nora Ellis/7/01.mp3']], ['Salt Road', ['Nora Ellis/Salt Road/01.mp3']]],
        ];
        yield 'an album tag in one of them' => [
            ['Nora Ellis/1/01.mp3' => ['album' => 'The Glass Harbour'], 'Nora Ellis/2/01.mp3' => []],
            [['1', ['Nora Ellis/1/01.mp3']], ['2', ['Nora Ellis/2/01.mp3']]],
        ];
    }

    /** @return iterable<string, array{Paths, list<array{string, list<string>}>}> */
    public static function looseFiles(): iterable
    {
        yield 'a loose file beside book folders' => [
            ['Nora Ellis/Tides/Salt Road/01.mp3', 'Nora Ellis/Tides/Salt Road/02.mp3', 'Nora Ellis/Tides/The Glass Harbour/01.mp3', 'Nora Ellis/Tides/Winter Letters.m4b'],
            [
                ['Winter Letters', ['Nora Ellis/Tides/Winter Letters.m4b']],
                ['Salt Road', ['Nora Ellis/Tides/Salt Road/01.mp3', 'Nora Ellis/Tides/Salt Road/02.mp3']],
                ['The Glass Harbour', ['Nora Ellis/Tides/The Glass Harbour/01.mp3']],
            ],
        ];
        yield 'loose parts beside a book folder' => [
            ['Nora Ellis/Salt Road/01.mp3', 'Nora Ellis/Winter Letters - Part 1.mp3', 'Nora Ellis/Winter Letters - Part 2.mp3'],
            [
                ['Winter Letters', ['Nora Ellis/Winter Letters - Part 1.mp3', 'Nora Ellis/Winter Letters - Part 2.mp3']],
                ['Salt Road', ['Nora Ellis/Salt Road/01.mp3']],
            ],
        ];
        yield 'files with different names and no album tag' => [
            ['Nora Ellis/Salt Road.m4b', 'Nora Ellis/Winter Letters.m4b'],
            [['Salt Road', ['Nora Ellis/Salt Road.m4b']], ['Winter Letters', ['Nora Ellis/Winter Letters.m4b']]],
        ];
        yield 'one title in two formats' => [
            ['Nora Ellis/Salt Road.m4b', 'Nora Ellis/Salt Road.mp3'],
            [['Salt Road', ['Nora Ellis/Salt Road.m4b']], ['Salt Road', ['Nora Ellis/Salt Road.mp3']]],
        ];
        yield 'files in the root of the library' => [
            ['Salt Road.m4b', 'Winter Letters.m4b'],
            [['Salt Road', ['Salt Road.m4b']], ['Winter Letters', ['Winter Letters.m4b']]],
        ];
        yield 'one file in the root of the library' => [['Salt Road.m4b'], [['Salt Road', ['Salt Road.m4b']]]];
        yield 'an album tag for each book of a folder' => [
            [
                'Nora Ellis/Road 1.mp3' => ['album' => 'Salt Road'],
                'Nora Ellis/Road 2.mp3' => ['album' => 'Salt Road'],
                'Nora Ellis/Letters 1.mp3' => ['album' => 'Winter Letters'],
                'Nora Ellis/Letters 2.mp3' => ['album' => 'Winter Letters'],
            ],
            [
                ['Letters', ['Nora Ellis/Letters 1.mp3', 'Nora Ellis/Letters 2.mp3']],
                ['Road', ['Nora Ellis/Road 1.mp3', 'Nora Ellis/Road 2.mp3']],
            ],
        ];
        yield 'one album tag over different names' => [
            [
                'Salt Road/Arrival.mp3' => ['album' => 'Salt Road', 'track' => 2],
                'Salt Road/Winter.mp3' => ['album' => ' salt road', 'track' => 1],
            ],
            [['Salt Road', ['Salt Road/Winter.mp3', 'Salt Road/Arrival.mp3']]],
        ];
        yield 'a file that lost its album tag' => [
            [
                'Salt Road/Part 1.mp3' => ['album' => 'Salt Road'],
                'Salt Road/Part 2.mp3' => [],
                'Salt Road/Part 3.mp3' => ['album' => 'Salt Road'],
            ],
            [['Salt Road', ['Salt Road/Part 1.mp3', 'Salt Road/Part 2.mp3', 'Salt Road/Part 3.mp3']]],
        ];
        yield 'an untagged book beside a tagged one' => [
            ['Nora Ellis/Salt Road.m4b' => ['album' => 'Salt Road'], 'Nora Ellis/Winter Letters.m4b' => []],
            [['Salt Road', ['Nora Ellis/Salt Road.m4b']], ['Winter Letters', ['Nora Ellis/Winter Letters.m4b']]],
        ];
        foreach (['Track 1', 'Salt Road 1', '1 Salt Road', 'Spor 1', 'Spår 1', 'Titel 1', 'Kapitel 1', 'Salt Road 1-2', 'Salt Road 1 of 2', '2004 - Salt Road 1'] as $name) {
            $paths = ["Nora Ellis/Salt Road/{$name}.mp3", 'Nora Ellis/Salt Road/' . str_replace('1', '3', $name) . '.mp3'];
            yield "names that differ in the number of {$name}" => [$paths, [['Salt Road', $paths]]];
        }
        yield 'LibriVox: halves of a chapter in the folder of a part' => [
            ['Salt Road/Part 1/salt_road_1a_ellis_64kb.mp3', 'Salt Road/Part 1/salt_road_1b_ellis_64kb.mp3', 'Salt Road/Part 2/salt_road_2a_ellis_64kb.mp3'],
            [['Salt Road', ['Salt Road/Part 1/salt_road_1a_ellis_64kb.mp3', 'Salt Road/Part 1/salt_road_1b_ellis_64kb.mp3', 'Salt Road/Part 2/salt_road_2a_ellis_64kb.mp3']]],
        ];
        yield 'LibriVox: two chapters in one file' => [
            ['Salt Road/saltroad_01-02_ellis_64kb.mp3', 'Salt Road/saltroad_03_ellis_64kb.mp3'],
            [['Salt Road', ['Salt Road/saltroad_01-02_ellis_64kb.mp3', 'Salt Road/saltroad_03_ellis_64kb.mp3']]],
        ];
        foreach (['Tides Vol 1', 'Tides Book 1', 'Tides Bind 1', 'Tides Band 1', 'Folge 1', 'Tides 2011'] as $name) {
            $other = strtr($name, '1', '2');
            $paths = ["Tides/{$name}.mp3", "Tides/{$other}.mp3"];
            yield "names that differ in the volume or year of {$name}" => [$paths, [[$name, [$paths[0]]], [$other, [$paths[1]]]]];
        }
    }

    /** @return iterable<string, array{Paths, list<array{string, list<string>}>}> */
    public static function numberedFiles(): iterable
    {
        yield 'a title behind each chapter number' => [
            ['Nora Ellis/Salt Road/01 - Arrival.mp3', 'Nora Ellis/Salt Road/02 - Winter.mp3', 'Nora Ellis/Salt Road/10 - Landing.mp3'],
            [['Salt Road', ['Nora Ellis/Salt Road/01 - Arrival.mp3', 'Nora Ellis/Salt Road/02 - Winter.mp3', 'Nora Ellis/Salt Road/10 - Landing.mp3']]],
        ];
        yield 'chapters that count from 0' => [
            ['Salt Road/00 Preface.mp3', 'Salt Road/01 Arrival.mp3'],
            [['Salt Road', ['Salt Road/00 Preface.mp3', 'Salt Road/01 Arrival.mp3']]],
        ];
        yield 'numbers that start later' => [
            ['Salt Road/02 - Arrival.mp3', 'Salt Road/03 - Winter.mp3'],
            [['Arrival', ['Salt Road/02 - Arrival.mp3']], ['Winter', ['Salt Road/03 - Winter.mp3']]],
        ];
        yield 'a number that stands twice' => [
            ['Nora Ellis/1 - Arrival.mp3', 'Nora Ellis/1 - Winter.mp3'],
            [['Arrival', ['Nora Ellis/1 - Arrival.mp3']], ['Winter', ['Nora Ellis/1 - Winter.mp3']]],
        ];
        yield 'a file without a number beside the chapters' => [
            ['Salt Road/01 - Arrival.mp3', 'Salt Road/02 - Winter.mp3', 'Salt Road/Interview.mp3'],
            [['Salt Road', ['Salt Road/01 - Arrival.mp3', 'Salt Road/02 - Winter.mp3']], ['Interview', ['Salt Road/Interview.mp3']]],
        ];
        yield 'M4B files hold a whole book each' => [
            ['Nora Ellis/Tides/1 - The Glass Harbour.M4B', 'Nora Ellis/Tides/2 - Salt Road.M4B'],
            [['The Glass Harbour', ['Nora Ellis/Tides/1 - The Glass Harbour.M4B']], ['Salt Road', ['Nora Ellis/Tides/2 - Salt Road.M4B']]],
        ];
        yield 'an M4B file beside the chapters of another book' => [
            ['Nora Ellis/01 - Arrival.mp3', 'Nora Ellis/02 - Winter.mp3', 'Nora Ellis/3 - The Glass Harbour.m4b'],
            [['Nora Ellis', ['Nora Ellis/01 - Arrival.mp3', 'Nora Ellis/02 - Winter.mp3']], ['The Glass Harbour', ['Nora Ellis/3 - The Glass Harbour.m4b']]],
        ];
        yield 'M4B files that differ in the number alone' => [
            ['Salt Road/1 Salt Road.m4b', 'Salt Road/2 Salt Road.m4b'],
            [['Salt Road', ['Salt Road/1 Salt Road.m4b', 'Salt Road/2 Salt Road.m4b']]],
        ];
        yield 'years are no chapter numbers' => [
            ['Nora Ellis/1 - Arrival.mp3', 'Nora Ellis/2 - Winter.mp3', 'Nora Ellis/2004 - Salt Road.mp3'],
            [['Nora Ellis', ['Nora Ellis/1 - Arrival.mp3', 'Nora Ellis/2 - Winter.mp3']], ['Salt Road', ['Nora Ellis/2004 - Salt Road.mp3']]],
        ];
        yield 'whole books of a series as numbered MP3 files read as chapters, because their names look the same' => [
            ['Nora Ellis/Tides/1 The Glass Harbour.mp3', 'Nora Ellis/Tides/2 Salt Road.mp3'],
            [['Tides', ['Nora Ellis/Tides/1 The Glass Harbour.mp3', 'Nora Ellis/Tides/2 Salt Road.mp3']]],
        ];
        yield 'album tags tell the books of a series apart' => [
            [
                'Nora Ellis/Tides/1 The Glass Harbour.mp3' => ['album' => 'The Glass Harbour'],
                'Nora Ellis/Tides/2 Salt Road.mp3' => ['album' => 'Salt Road'],
            ],
            [['1 The Glass Harbour', ['Nora Ellis/Tides/1 The Glass Harbour.mp3']], ['2 Salt Road', ['Nora Ellis/Tides/2 Salt Road.mp3']]],
        ];
    }

    /** @return iterable<string, array{Paths, list<array{string, list<string>}>}> */
    public static function recordings(): iterable
    {
        yield 'a folder for each narrator' => [
            [
                'Nora Ellis/Salt Road {Ian Reed}/01.mp3' => ['album' => 'Salt Road', 'narrator' => 'Ian Reed'],
                'Nora Ellis/Salt Road {May Olsen}/01.mp3' => ['album' => 'Salt Road', 'narrator' => 'May Olsen'],
            ],
            [
                ['Salt Road', ['Nora Ellis/Salt Road {Ian Reed}/01.mp3']],
                ['Salt Road', ['Nora Ellis/Salt Road {May Olsen}/01.mp3']],
            ],
        ];
        yield 'single files with one album tag and the narrators as composers' => [
            [
                'Nora Ellis/Salt Road.m4b' => ['album' => 'Salt Road', 'composer' => 'Ian Reed', 'track' => 1],
                'Nora Ellis/Salt Road 2.m4b' => ['album' => 'Salt Road', 'composer' => 'May Olsen', 'track' => 1],
            ],
            [
                ['Salt Road', ['Nora Ellis/Salt Road.m4b']],
                ['Salt Road 2', ['Nora Ellis/Salt Road 2.m4b']],
            ],
        ];
        yield 'single files with one album tag and a narrator in each name' => [
            [
                'Nora Ellis/Salt Road {Ian Reed}.m4b' => ['album' => 'Salt Road'],
                'Nora Ellis/Salt Road {May Olsen}.m4b' => ['album' => 'Salt Road'],
            ],
            [
                ['Salt Road', ['Nora Ellis/Salt Road {Ian Reed}.m4b']],
                ['Salt Road', ['Nora Ellis/Salt Road {May Olsen}.m4b']],
            ],
        ];
        yield 'a reader for each disc' => [
            [
                'Salt Road/1-01.mp3' => ['album' => 'Salt Road', 'narrator' => 'Ian Reed', 'disc' => 1, 'track' => 1],
                'Salt Road/2-01.mp3' => ['album' => 'Salt Road', 'narrator' => 'May Olsen', 'disc' => 2, 'track' => 1],
            ],
            [['Salt Road', ['Salt Road/1-01.mp3', 'Salt Road/2-01.mp3']]],
        ];
        yield 'LibriVox: a reader for each chapter' => [
            [
                'Salt Road/saltroad_01_ellis_64kb.mp3' => ['album' => 'Salt Road', 'narrator' => 'Ian Reed', 'track' => 1],
                'Salt Road/saltroad_02_ellis_64kb.mp3' => ['album' => 'Salt Road', 'narrator' => 'May Olsen', 'track' => 2],
                'Salt Road/saltroad_03_ellis_64kb.mp3' => ['album' => 'Salt Road', 'narrator' => 'Ian Reed', 'track' => 3],
            ],
            [['Salt Road', ['Salt Road/saltroad_01_ellis_64kb.mp3', 'Salt Road/saltroad_02_ellis_64kb.mp3', 'Salt Road/saltroad_03_ellis_64kb.mp3']]],
        ];
    }

    /** @return iterable<string, array{Paths, list<array{string, list<string>}>}> */
    public static function layoutsOfTools(): iterable
    {
        yield 'Audiobookshelf: series, book and single file' => [
            [
                'Salt Road.m4b',
                '1945 - Winter Letters/Audiobook.mp3',
                'Nora Ellis/Tides/Vol 1 - 1994 - The Glass Harbour {Ian Reed}/Audio Track 1.mp3',
                'Nora Ellis/Tides/Vol 1 - 1994 - The Glass Harbour {Ian Reed}/Audio Track 2.mp3',
                'Nora Ellis/Tides/Vol 2 - 1995 - The Stone Pier/Audiobook.m4b',
            ],
            [
                ['Salt Road', ['Salt Road.m4b']],
                ['Winter Letters', ['1945 - Winter Letters/Audiobook.mp3']],
                ['The Glass Harbour', [
                    'Nora Ellis/Tides/Vol 1 - 1994 - The Glass Harbour {Ian Reed}/Audio Track 1.mp3',
                    'Nora Ellis/Tides/Vol 1 - 1994 - The Glass Harbour {Ian Reed}/Audio Track 2.mp3',
                ]],
                ['The Stone Pier', ['Nora Ellis/Tides/Vol 2 - 1995 - The Stone Pier/Audiobook.m4b']],
            ],
        ];
        yield 'Libation: one file' => [
            ['Salt Road [B0SAMPLE01]/Salt Road꞉ A Journey [B0SAMPLE01].m4b'],
            [['Salt Road', ['Salt Road [B0SAMPLE01]/Salt Road꞉ A Journey [B0SAMPLE01].m4b']]],
        ];
        yield 'Libation: a file for each chapter' => [
            [
                'Salt Road [B0SAMPLE01]/Salt Road [B0SAMPLE01] - 01 - Winter.mp3' => ['album' => 'Salt Road', 'track' => 1],
                'Salt Road [B0SAMPLE01]/Salt Road [B0SAMPLE01] - 02 - Arrival.mp3' => ['album' => 'Salt Road', 'track' => 2],
            ],
            [['Salt Road', ['Salt Road [B0SAMPLE01]/Salt Road [B0SAMPLE01] - 01 - Winter.mp3', 'Salt Road [B0SAMPLE01]/Salt Road [B0SAMPLE01] - 02 - Arrival.mp3']]],
        ];
        yield 'Libation: the chapters of two books in one folder' => [
            [
                'Books/Salt Road [B0SAMPLE01] - 01 - Winter.mp3' => ['album' => 'Salt Road'],
                'Books/Salt Road [B0SAMPLE01] - 02 - Arrival.mp3' => ['album' => 'Salt Road'],
                'Books/Winter Letters [B0SAMPLE02] - 01 - Pier.mp3' => ['album' => 'Winter Letters'],
                'Books/Winter Letters [B0SAMPLE02] - 02 - Coast.mp3' => ['album' => 'Winter Letters'],
            ],
            [
                ['Salt Road', ['Books/Salt Road [B0SAMPLE01] - 01 - Winter.mp3', 'Books/Salt Road [B0SAMPLE01] - 02 - Arrival.mp3']],
                ['Winter Letters', ['Books/Winter Letters [B0SAMPLE02] - 01 - Pier.mp3', 'Books/Winter Letters [B0SAMPLE02] - 02 - Coast.mp3']],
            ],
        ];
        yield 'm4b-tool: split into chapters' => [
            [
                'Nora Ellis/Salt Road/001-winter.mp3' => ['album' => 'Salt Road'],
                'Nora Ellis/Salt Road/002-arrival.mp3' => ['album' => 'Salt Road'],
            ],
            [['Salt Road', ['Nora Ellis/Salt Road/001-winter.mp3', 'Nora Ellis/Salt Road/002-arrival.mp3']]],
        ];
        yield 'm4b-tool: merged files of a series' => [
            ['Fantasy/Nora Ellis/Tides/1 - The Glass Harbour.m4b', 'Fantasy/Nora Ellis/Tides/2 - Salt Road.m4b'],
            [
                ['The Glass Harbour', ['Fantasy/Nora Ellis/Tides/1 - The Glass Harbour.m4b']],
                ['Salt Road', ['Fantasy/Nora Ellis/Tides/2 - Salt Road.m4b']],
            ],
        ];
        yield 'Plex guide' => [
            [
                'Nora Ellis/Tides/2004 - Salt Road [Tides 2]/Salt Road (2004) [Tides 2] - pt01.mp3',
                'Nora Ellis/Tides/2004 - Salt Road [Tides 2]/Salt Road (2004) [Tides 2] - pt02.mp3',
            ],
            [['Salt Road', [
                'Nora Ellis/Tides/2004 - Salt Road [Tides 2]/Salt Road (2004) [Tides 2] - pt01.mp3',
                'Nora Ellis/Tides/2004 - Salt Road [Tides 2]/Salt Road (2004) [Tides 2] - pt02.mp3',
            ]]],
        ];
        yield 'Emby: chapters in the root of the library' => [
            ['1- Salt Road - Chapter 1.mp3', '2- Salt Road - Chapter 2.mp3', '1- Winter Letters - Chapter 1.mp3', '2- Winter Letters - Chapter 2.mp3'],
            [
                ['Salt Road', ['1- Salt Road - Chapter 1.mp3', '2- Salt Road - Chapter 2.mp3']],
                ['Winter Letters', ['1- Winter Letters - Chapter 1.mp3', '2- Winter Letters - Chapter 2.mp3']],
            ],
        ];
        yield 'Jellyfin: book folders with and without an author' => [
            ['Nora Ellis/Salt Road/Salt Road.flac', 'Nora Ellis/The Stone Pier/The Stone Pier.mp3', 'Winter Letters/Winter Letters.aac'],
            [
                ['Salt Road', ['Nora Ellis/Salt Road/Salt Road.flac']],
                ['The Stone Pier', ['Nora Ellis/The Stone Pier/The Stone Pier.mp3']],
                ['Winter Letters', ['Winter Letters/Winter Letters.aac']],
            ],
        ];
    }

    /**
     * @param Paths                     $files
     * @param array<string, int|string> $facts what the names say beside the title
     */
    #[DataProvider('places')]
    public function testReadsAuthorAndSeriesFromTheFoldersAbove(array $files, ?string $title, array $facts): void
    {
        $name = new BookGrouping()->group(self::files($files))[0]->name;

        self::assertSame(
            ['title' => $title, 'author' => null, 'series' => null, 'place' => null, 'year' => null, 'narrator' => null, 'asin' => null, ...$facts],
            get_object_vars($name),
        );
    }

    /** @return iterable<string, array{Paths, ?string, array<string, int|string>}> */
    public static function places(): iterable
    {
        yield 'title' => [['Salt Road/01.mp3'], 'Salt Road', []];
        yield 'author and title' => [['Nora Ellis/Salt Road/01.mp3'], 'Salt Road', ['author' => 'Nora Ellis']];
        yield 'author, series and title' => [
            ['Nora Ellis/Tides/Vol 2.5 - 2004 - Salt Road {Ian Reed} [B0SAMPLE01]/01.mp3'],
            'Salt Road',
            ['author' => 'Nora Ellis', 'series' => 'Tides', 'place' => '2.5', 'year' => 2004, 'narrator' => 'Ian Reed', 'asin' => 'B0SAMPLE01'],
        ];
        yield 'm4b-tool: genre, author, series and title' => [
            ['Fantasy/Nora Ellis/Tides/1 - Salt Road/01.mp3'],
            'Salt Road',
            ['author' => 'Nora Ellis', 'series' => 'Tides', 'place' => '1'],
        ];
        yield 'm4b-tool: genre, author and title, with a tag that names the author' => [
            ['Fantasy/J.K. Ellis/Salt Road/01.mp3' => ['artist' => 'J. K. Ellis']],
            'Salt Road',
            ['author' => 'J.K. Ellis'],
        ];
        yield 'Plex guide: series in the title folder' => [
            ['Nora Ellis/2004 - Salt Road [Tides 2]/01.mp3'],
            'Salt Road',
            ['author' => 'Nora Ellis', 'series' => 'Tides', 'place' => '2', 'year' => 2004],
        ];
        yield 'loose file in a series' => [
            ['Nora Ellis/Tides/2 - Salt Road {Ian Reed}.m4b', 'Nora Ellis/Tides/The Glass Harbour/01.mp3'],
            'Salt Road',
            ['author' => 'Nora Ellis', 'series' => 'Tides', 'place' => '2', 'narrator' => 'Ian Reed'],
        ];
        yield 'a file named like its folder, above another book' => [
            ['Nora Ellis/Salt Road/Salt Road.m4b', 'Nora Ellis/Salt Road/Bonus/Map.mp3'],
            'Salt Road',
            ['author' => 'Nora Ellis'],
        ];
        yield 'the only file in the folder of its author' => [
            ['Nora Ellis/Salt Road.m4b' => ['albumArtist' => 'Nora Ellis']],
            'Salt Road',
            ['author' => 'Nora Ellis'],
        ];
        yield 'numbered files in the root of the library' => [['01.mp3', '02.mp3'], null, []];
        yield 'disc folders in the root of the library' => [['CD1/01.mp3', 'CD2/01.mp3'], null, []];
    }

    public function testFilesThatAreGoneNeitherNameABookNorShareItsFolder(): void
    {
        $gone = ['Nora Ellis/Salt Road/01 - Arrival.mp3', 'Nora Ellis/Salt Road/02 - Winter.mp3', 'Nora Ellis/Salt Road/More/01.mp3'];
        $books = new BookGrouping()->group(self::files([
            $gone[0] => ['album' => 'Salt Road'],
            $gone[1] => ['album' => 'Salt Road'],
            $gone[2] => ['album' => 'More'],
            'Nora Ellis/Salt Road/salt_road_64kb.mp3' => ['album' => 'Salt Road (Unabridged)'],
        ]), gone: $gone);

        $edition = array_find($books, static fn (GroupedBook $book): bool => $book->files[0]->album === 'Salt Road (Unabridged)');
        self::assertNotNull($edition);
        self::assertSame(['Salt Road', 'Nora Ellis', null], [$edition->name->title, $edition->name->author, $edition->name->series]);
    }

    /** @return list<string> */
    private static function numbered(string $format, int $count): array
    {
        return array_map(static fn (int $number): string => sprintf($format, $number), range(1, $count));
    }

    /**
     * @param Paths $files
     *
     * @return list<SpokenAudioFile>
     */
    private static function files(array $files): array
    {
        $list = [];
        foreach ($files as $path => $tags) {
            $list[] = is_string($tags) ? new SpokenAudioFile($tags) : new SpokenAudioFile((string) $path, ...$tags);
        }

        return $list;
    }
}
