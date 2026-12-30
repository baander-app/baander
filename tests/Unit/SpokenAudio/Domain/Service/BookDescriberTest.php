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
                artists: ['Bodil Kjer', 'Dirch Passer'],
                narrators: ['Dirch Passer'],
                series: 'Tides',
                part: '2',
                date: '2004-05-01',
                publisher: 'Harbour Press',
                description: 'A road of salt.',
                asin: 'B0SAMPLE01',
                isbn: '9780000000002',
            )],
            [
                'title' => 'Salt Road', 'subtitle' => 'A Journey', 'authors' => ['Bodil Kjer'], 'narrators' => ['Dirch Passer'], 'series' => 'Tides',
                'place' => '2', 'year' => 2004, 'publisher' => 'Harbour Press', 'description' => 'A road of salt.', 'asin' => 'B0SAMPLE01', 'isbn' => '9780000000002',
            ],
        ];
        yield 'the value that most files carry' => [
            [new AudioTags(album: 'Salt Raod'), new AudioTags(album: 'Salt Road'), new AudioTags(album: 'Salt Road')],
            ['title' => 'Salt Road'],
        ];
        yield 'the album artist before the artist' => [[new AudioTags(artists: ['Dirch Passer'], albumArtists: ['Bodil Kjer'])], ['authors' => ['Bodil Kjer']]];
        yield 'the narrator as artist' => [[new AudioTags(artists: ['dirch passer'], narrators: ['Dirch Passer'])], ['narrators' => ['Dirch Passer']]];
        yield 'the narrators of all chapters' => [
            [new AudioTags(narrators: ['Dirch Passer']), new AudioTags(narrators: ['Kirsten Walther']), new AudioTags(narrators: ['Dirch Passer'])],
            ['narrators' => ['Dirch Passer', 'Kirsten Walther']],
        ];
        yield 'several names in one tag' => [[new AudioTags(albumArtists: ['Bodil Kjer & Ove Sprogøe; Karl Stegger'])], ['authors' => ['Bodil Kjer', 'Ove Sprogøe', 'Karl Stegger']]];
        yield 'the title tag of a single file' => [[new AudioTags(title: 'Salt Road')], ['title' => 'Salt Road']];
        yield 'title tags name the chapters of several files' => [[new AudioTags(title: 'Arrival'), new AudioTags(title: 'Winter')], []];
        yield 'LibriVox: names of files in the tags' => [[new AudioTags(album: 'salt_road', artists: ['kjer_b'])], []];
        yield 'LibriVox: number of the recording' => [[new AudioTags(album: 'Salt Road (version 10)')], ['title' => 'Salt Road']];
        yield 'LibriVox: author behind the title' => [
            [new AudioTags(album: 'Salt Road and Other Tales by Bodil Kjer', artists: ['Bodil Kjer'])],
            ['title' => 'Salt Road and Other Tales', 'authors' => ['Bodil Kjer']],
        ];
        yield 'a title that only sounds like it' => [[new AudioTags(album: 'Stand by Me', artists: ['Bodil Kjer'])], ['title' => 'Stand by Me', 'authors' => ['Bodil Kjer']]];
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
        $facts = new BookDescriber()->describe(new BookFacts(), [new AudioTags(series: 'Tides')], new BookName('Salt Road', 'Bodil Kjer', 'Coast', '7'), 'file');

        self::assertSame(['Tides', null], [$facts->series, $facts->place]);
    }

    public function testABookThatNothingNamesHasTheNameOfItsFile(): void
    {
        self::assertSame('01', new BookDescriber()->describe(new BookFacts(), [new AudioTags()], new BookName(null), '01')->title);
    }
}
