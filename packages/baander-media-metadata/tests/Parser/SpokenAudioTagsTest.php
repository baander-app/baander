<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Parser;

use Baander\MediaMetadata\Model\Chapter;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use Baander\MediaMetadata\Parser\SpokenAudioTags;
use Baander\MediaMetadata\Reader\Id3Reader;
use Baander\MediaMetadata\Reader\Mp4Reader;
use Baander\MediaMetadata\Reader\OggReader;
use Baander\MediaMetadata\Tests\Support\SpokenAudioFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SpokenAudioTagsTest extends TestCase
{
    private const string FILES = __DIR__ . '/../Fixtures/spoken-audio/';

    /** @var list<string> */
    private array $made = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->made);
    }

    public function testReadsTheAtomsOfAnAudiobook(): void
    {
        $metadata = $this->mp4('chapter-track.m4b');

        self::assertSame(['Ib Mossin'], $metadata->getNarrators());
        self::assertSame(['Harbour Nights', '2'], [$metadata->getSeries(), $metadata->getSeriesPlace()]);
        self::assertSame('A Harbour Story', $metadata->getSubtitle());
        self::assertSame('Bånder Press', $metadata->getPublisher());
        self::assertSame('A keeper folds a light out of old letters.', $metadata->getLongDescription());
        self::assertSame('2024-03-05', $metadata->getReleasedAt());
        self::assertSame('B000000000', $metadata->getAsin());
    }

    public function testReadsTheFramesOfAnMp3(): void
    {
        $metadata = new Id3Reader(new NullLogger())->read(self::FILES . 'id3-chapters.mp3');

        self::assertSame(['Lone Hertz', 'Poul Bundgaard'], $metadata->getArtists());
        self::assertSame(['Ib Mossin'], $metadata->getNarrators(), 'The composer is the narrator where no tag names one.');
        self::assertSame(['Harbour Nights', '2'], [$metadata->getSeries(), $metadata->getSeriesPlace()]);
        self::assertSame('A Harbour Story', $metadata->getSubtitle());
        self::assertSame('Bånder Press', $metadata->getPublisher());
        self::assertSame('A keeper folds a light.', $metadata->getLongDescription());
        self::assertSame('2024-03-05', $metadata->getReleasedAt());
        self::assertSame('https://baander.app/lighthouse.xml', $metadata->getFeedUrl());
        self::assertSame('lighthouse-2', $metadata->getEpisodeId());
    }

    public function testReadsTheCommentsOfAnOpusFile(): void
    {
        $metadata = new OggReader(new NullLogger())->read(self::FILES . 'comment-chapters.opus');

        self::assertSame(['Ib Mossin'], $metadata->getNarrators());
        self::assertSame(['Harbour Nights', '2'], [$metadata->getSeries(), $metadata->getSeriesPlace()]);
    }

    public function testANarratorTagWinsOverTheComposers(): void
    {
        $composers = ['COMPOSER' => ['Ib Mossin', 'Poul Bundgaard']];

        self::assertSame(['Ib Mossin', 'Poul Bundgaard'], self::filled($composers)->getNarrators());
        self::assertSame(['Astrid Villaume'], self::filled($composers + ['NARRATOR' => ['Astrid Villaume']])->getNarrators());
    }

    /** A movement holds a whole number, so the free-form tag that can say `2.5` comes first. */
    public function testTheMovementNamesTheSeriesWhereNoOtherTagDoes(): void
    {
        $movement = ["\xA9mvn" => ['Harbour Nights'], "\xA9mvi" => ['3']];

        self::assertSame(['Harbour Nights', '3'], [self::filled($movement)->getSeries(), self::filled($movement)->getSeriesPlace()]);
        self::assertSame('2.5', self::filled(['SERIES-PART' => ['Book 02.5']] + $movement)->getSeriesPlace());
        self::assertSame('1', self::filled(['MVIN' => ['1/4']])->getSeriesPlace());
        self::assertNull(self::filled(['SERIES-PART' => ['last']])->getSeriesPlace());
    }

    public function testReadsTheNumbersOfAnEpisodeAndTheIsbnOfABook(): void
    {
        $metadata = self::filled(['tvsn' => ['2'], 'tves' => ['0'], 'EPISODE' => ['14/20'], 'ISBN' => ['9780306406157']]);

        self::assertSame([2, 14, '9780306406157'], [$metadata->getSeason(), $metadata->getEpisode(), $metadata->getIsbn()]);
        self::assertNull(self::filled(['tves' => ['0']])->getEpisode());
    }

    #[DataProvider('dates')]
    public function testReadsDates(string $tag, ?string $expected): void
    {
        self::assertSame($expected, self::filled(['TDRL' => [$tag]])->getReleasedAt());
    }

    /** @return iterable<array{string, ?string}> */
    public static function dates(): iterable
    {
        yield ['2026-03-03', '2026-03-03'];
        yield ['20260303', '2026-03-03'];
        yield ['2026-03-03T06', '2026-03-03T06:00:00+00:00'];
        yield ['2026-03-03T06:00Z', '2026-03-03T06:00:00+00:00'];
        yield ['Tue, 03 Mar 2026 06:00 GMT', '2026-03-03T06:00:00+00:00'];
        yield ['3 Mar 2026 06:00 +0100', '2026-03-03T06:00:00+01:00'];
        yield ['Tue, 03 Mar 2026 06:00:00 GMT', '2026-03-03T06:00:00+00:00'];
        yield ['3 Mar 2026 06:00:00 +0100', '2026-03-03T06:00:00+01:00'];
        // A wrong day of the week does not move the date.
        yield ['Mon, 03 Mar 2026 06:00:00 GMT', '2026-03-03T06:00:00+00:00'];
        yield ['2026-03-03T06:00:00Z', '2026-03-03T06:00:00+00:00'];
        yield ['2026-03-03 06:00:00.000', '2026-03-03T06:00:00+00:00'];
        yield ['2026-03-03T06:00', '2026-03-03T06:00:00+00:00'];
        yield ['2026', null];
        yield ['2026-03', null];
        yield ['2026-02-30', null];
        yield ['20260230', null];
        yield ['0000-00-00', null];
        yield ['soon', null];
    }

    /** ID3v2.3 keeps the year in one frame, and the day and the month in another. */
    public function testReadsTheDateOfAnId3v23Tag(): void
    {
        $frames = '';
        foreach (['TYER' => '2024', 'TDAT' => '0503'] as $id => $text) {
            $frames .= $id . pack('N', strlen($text) + 1) . "\0\0\0" . $text;
        }

        $metadata = new Id3Reader(new NullLogger())->readBytes("ID3\x03\0\0\0\0\0" . chr(strlen($frames)) . $frames);

        self::assertSame('2024-03-05', $metadata->getReleasedAt());
    }

    /** @return iterable<string, array{string, float}> */
    public static function filesWithChapters(): iterable
    {
        yield 'a text track' => ['chapter-track.m4b', 12.0];
        yield 'a list of the container' => ['chapter-list.m4b', 12.0];
        yield 'ID3 frames, the last one stored first' => ['id3-chapters.mp3', 12.0];
        yield 'comments on two pages' => ['comment-chapters.opus', 12.0];
    }

    #[DataProvider('filesWithChapters')]
    public function testReadsTheChaptersOfEachFormatInTheOrderOfTime(string $file, float $length): void
    {
        $metadata = match (pathinfo($file, PATHINFO_EXTENSION)) {
            'm4b' => $this->mp4($file),
            'mp3' => new Id3Reader(new NullLogger())->read(self::FILES . $file),
            default => new OggReader(new NullLogger())->read(self::FILES . $file),
        };

        $expected = array_map(static fn (array $chapter): Chapter => new Chapter(...$chapter), SpokenAudioFiles::CHAPTERS);
        self::assertEquals($expected, $metadata->getChapters($length));
    }

    public function testReadsEveryChapterOfALongList(): void
    {
        $file = $this->copy('chapter-list.m4b');
        $parts = array_map(static fn (int $part): array => ["Part $part", (float) $part, $part + 1.0], range(0, 299));
        SpokenAudioFiles::tagMp4($file, '', $parts);

        $chapters = new Mp4Reader(new NullLogger())->read($file)->getChapters(300.0);

        self::assertCount(300, $chapters);
        self::assertEquals(new Chapter('Part 299', 299.0, 300.0), $chapters[299]);
    }

    /** iTunes writes the feed as text with its encoding in front, the standard as a bare address. */
    public function testReadsTheFeedAddressInBothForms(): void
    {
        foreach (['https://baander.app/feed.xml', "\0https://baander.app/feed.xml\0"] as $data) {
            $frame = 'WFED' . pack('N', strlen($data)) . "\0\0" . $data;
            $metadata = new Id3Reader(new NullLogger())->readBytes("ID3\x03\0\0\0\0\0" . chr(strlen($frame)) . $frame);

            self::assertSame('https://baander.app/feed.xml', $metadata->getFeedUrl());
        }
    }

    public function testAFileWithDamagedChaptersKeepsItsOtherTags(): void
    {
        $bytes = (string) file_get_contents(self::FILES . 'chapter-track.m4b');
        $file = $this->copy('chapter-track.m4b');
        foreach (['stsz', 'stts', 'stsc', 'stco', 'tref'] as $atom) {
            $last = (int) strrpos($bytes, $atom);
            $damaged = substr_replace($bytes, str_repeat("\xFF", 12), $last + 4, 12);
            file_put_contents($file, $damaged);

            self::assertSame('The Paper Lighthouse', new Mp4Reader(new NullLogger())->read($file)->getTitle(), $atom);
        }
    }

    public function testMusicHasNoneOfTheseFacts(): void
    {
        $metadata = new Mp4Reader(new NullLogger())->read(__DIR__ . '/../Fixtures/tagged-aac.m4a');

        self::assertSame('Encoded AAC', $metadata->getTitle());
        self::assertSame([], $metadata->getNarrators());
        self::assertSame([], $metadata->getChapters(180.0));
        self::assertNull($metadata->getSeries());
        self::assertNull($metadata->getReleasedAt());
    }

    /** @param array<string, list<string>> $tags */
    private static function filled(array $tags): ExtractedMetadata
    {
        $metadata = new ExtractedMetadata();
        SpokenAudioTags::fill($metadata, static fn (string $name): array => $tags[$name] ?? []);

        return $metadata;
    }

    private function mp4(string $file): ExtractedMetadata
    {
        return new Mp4Reader(new NullLogger())->read(self::FILES . $file);
    }

    private function copy(string $file): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'baander-spoken-tags-');
        $this->made[] = $path;
        copy(self::FILES . $file, $path);

        return $path;
    }
}
