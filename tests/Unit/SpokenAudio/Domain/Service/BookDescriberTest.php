<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Service;

use App\SpokenAudio\Domain\Service\BookDescriber;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookDescriberTest extends TestCase
{
    /**
     * @param non-empty-list<AudioTags> $tags
     * @param array<string, mixed>      $facts those that differ from the folder's, which says "Folder Title" by "Folder Author"
     */
    #[DataProvider('tags')]
    public function testTakesEachFactFromTheTagsBeforeTheFolder(array $tags, array $facts): void
    {
        self::assertEquals(
            new BookFacts(...['title' => 'Folder Title', 'authors' => ['Folder Author'], ...$facts]),
            new BookDescriber()->describe(new BookFacts(), $tags, new BookName('Folder Title', 'Folder Author'), 'file'),
        );
    }

    /** @return iterable<string, array{non-empty-list<AudioTags>, array<string, mixed>}> */
    public static function tags(): iterable
    {
        yield 'no tags' => [[new AudioTags()], []];
        yield 'every tag' => [
            [new AudioTags(
                album: 'Salt Road',
                title: 'Arrival',
                subtitle: 'A Journey',
                artists: ['Nora Ellis', 'Ian Reed'],
                narrators: ['Ian Reed'],
                series: 'Tides',
                part: '2',
                date: '2004-05-01',
                publisher: 'Harbour Press',
                description: 'A road of salt.',
                asin: 'B0SAMPLE01',
                isbn: '9780000000002',
            )],
            [
                'title' => 'Salt Road', 'subtitle' => 'A Journey', 'authors' => ['Nora Ellis'], 'narrators' => ['Ian Reed'], 'series' => 'Tides',
                'place' => '2', 'year' => 2004, 'publisher' => 'Harbour Press', 'description' => 'A road of salt.', 'asin' => 'B0SAMPLE01', 'isbn' => '9780000000002',
            ],
        ];
        yield 'the value that most files carry' => [
            [new AudioTags(album: 'Salt Raod'), new AudioTags(album: 'Salt Road'), new AudioTags(album: 'Salt Road')],
            ['title' => 'Salt Road'],
        ];
        yield 'the album artist before the artist' => [[new AudioTags(artists: ['Ian Reed'], albumArtists: ['Nora Ellis'])], ['authors' => ['Nora Ellis']]];
        yield 'the narrator as artist' => [[new AudioTags(artists: ['ian reed'], narrators: ['Ian Reed'])], ['narrators' => ['Ian Reed']]];
        yield 'the narrators of all chapters' => [
            [new AudioTags(narrators: ['Ian Reed']), new AudioTags(narrators: ['May Olsen']), new AudioTags(narrators: ['Ian Reed'])],
            ['narrators' => ['Ian Reed', 'May Olsen']],
        ];
        yield 'several names in one tag' => [[new AudioTags(albumArtists: ['Nora Ellis & Ole Hav; Kim Sund'])], ['authors' => ['Nora Ellis', 'Ole Hav', 'Kim Sund']]];
        yield 'the title tag of a single file' => [[new AudioTags(title: 'Salt Road')], ['title' => 'Salt Road']];
        yield 'title tags name the chapters of several files' => [[new AudioTags(title: 'Arrival'), new AudioTags(title: 'Winter')], []];
        yield 'LibriVox: names of files in the tags' => [[new AudioTags(album: 'salt_road', artists: ['ellis_n'])], []];
        yield 'LibriVox: number of the recording' => [[new AudioTags(album: 'Salt Road (version 10)')], ['title' => 'Salt Road']];
        yield 'LibriVox: author behind the title' => [
            [new AudioTags(album: 'Salt Road and Other Tales by Nora Ellis', artists: ['Nora Ellis'])],
            ['title' => 'Salt Road and Other Tales', 'authors' => ['Nora Ellis']],
        ];
        yield 'a title that only sounds like it' => [[new AudioTags(album: 'Stand by Me', artists: ['Nora Ellis'])], ['title' => 'Stand by Me', 'authors' => ['Nora Ellis']]];
        yield 'a date without a year' => [[new AudioTags(date: '0000')], []];
        yield 'an empty tag' => [[new AudioTags(album: '  ')], []];
    }

    public function testTheFilesBesideTheAudioComeBeforeTheTags(): void
    {
        $facts = new BookDescriber()->describe(
            new BookFacts(title: 'Salt Road', series: 'Tides'),
            [new AudioTags(album: 'Salt Rd', series: 'tides', part: '2')],
            new BookName('Folder Title', 'Folder Author', 'Other Series', '7', 2004),
            'file',
        );

        self::assertEquals(new BookFacts(title: 'Salt Road', authors: ['Folder Author'], series: 'Tides', place: '2', year: 2004), $facts);
    }

    public function testThePlaceInAnotherSeriesDoesNotCount(): void
    {
        $facts = new BookDescriber()->describe(new BookFacts(), [new AudioTags(series: 'Tides')], new BookName('Salt Road', 'Nora Ellis', 'Coast', '7'), 'file');

        self::assertSame(['Tides', null], [$facts->series, $facts->place]);
    }

    public function testABookThatNothingNamesHasTheNameOfItsFile(): void
    {
        self::assertSame('01', new BookDescriber()->describe(new BookFacts(), [new AudioTags()], new BookName(null), '01')->title);
    }
}
