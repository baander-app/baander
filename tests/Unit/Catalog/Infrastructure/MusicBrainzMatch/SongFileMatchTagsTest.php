<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\MusicBrainzMatch;

use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseTags;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use App\Catalog\Infrastructure\MusicBrainzMatch\SongFileMatchTags;
use App\Library\Application\Port\LibraryMediaFileRefusedException;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Shared\Domain\Model\Uuid;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SongFileMatchTagsTest extends TestCase
{
    private const string RELEASE_ID = '6d1c3e5a-0b2f-4a7e-9c1d-3f5e7a9b1c2d';
    private const string OTHER_ID = 'a1b0f000-0000-4000-8000-000000000001';

    /** @var list<string> */
    private array $read = [];

    /** @return iterable<string, array{list<string|\Throwable|null>, ?string}> what each file holds and the ID found */
    public static function albums(): iterable
    {
        yield 'every file names it' => [[self::RELEASE_ID, self::RELEASE_ID], self::RELEASE_ID];
        yield 'one of three files names it' => [[null, '', self::RELEASE_ID], self::RELEASE_ID];
        yield 'two files name different releases' => [[self::RELEASE_ID, null, self::OTHER_ID], null];
        yield 'only the fourth file names one' => [[null, null, null, self::RELEASE_ID], null];
        yield 'text that is no ID is passed over' => [['unknown', strtoupper(self::RELEASE_ID)], self::RELEASE_ID];
        yield 'a file the reader fails on is passed over' => [[new \RuntimeException('truncated'), self::RELEASE_ID], self::RELEASE_ID];
        yield 'a file outside the library is not read' => [[new LibraryMediaFileRefusedException('outside'), self::RELEASE_ID], self::RELEASE_ID];
        yield 'no song' => [[], null];
    }

    /** @param list<string|\Throwable|null> $files */
    #[DataProvider('albums')]
    public function testTheOneReleaseThatTheFirstThreeFilesNameIsTheAlbums(array $files, ?string $expected): void
    {
        [$album, $songs] = self::album($files);

        self::assertSame($expected, $this->matchTags($album, $files)->ofAlbum($album, $songs)->releaseId);
        self::assertLessThanOrEqual(3, count($this->read));
    }

    public function testAFileModifiedBeforeTheTimeAskedForIsNotRead(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'baander-tagged-');
        self::assertIsString($file);
        try {
            touch($file, 1_700_000_000);
            [$album, $songs] = self::album([self::RELEASE_ID]);
            $tagged = $this->matchTags($album, [self::RELEASE_ID], $file);

            self::assertFalse($tagged->ofAlbum($album, $songs, new DateTimeImmutable('@1700000001'))->nameARelease());
            self::assertSame([], $this->read);
            self::assertSame(self::RELEASE_ID, $tagged->ofAlbum($album, $songs, new DateTimeImmutable('@1700000000'))->releaseId);
        } finally {
            unlink($file);
        }
    }

    public function testAnErrorThatIsNotAboutTheFileIsNotHidden(): void
    {
        [$album, $songs] = self::album([new \LogicException('The connection is lost.')]);
        $resolver = $this->createStub(LibraryMediaFileResolverInterface::class);
        $resolver->method('resolve')->willThrowException(new \LogicException('The connection is lost.'));

        $this->expectExceptionMessage('The connection is lost.');
        new SongFileMatchTags($resolver, $this->createStub(AlbumPortInterface::class), $this->createStub(MetadataContentReaderPortInterface::class), new NullLogger())->ofAlbum($album, $songs);
    }

    public function testTheBarcodeAndTheCatalogueNumbersCountWhenTheFilesThatHoldSomeAgree(): void
    {
        $file = static fn (?string $barcode, string ...$numbers): ExtractedMetadata => new ExtractedMetadata()->setBarcode($barcode)->setCatalogNumbers(array_values($numbers));
        $agreeing = [$file('093624943327', '9362-49433-2', 'W2 49433'), $file(null), $file('093624943327', '9362-49433-2', 'W2 49433')];
        $differing = [$file('093624943327', '9362-49433-2'), $file('602475920000', 'CAT-1')];
        $placeholders = [$file('000000000000', '[none]'), $file('[none]')];

        [$album, $songs] = self::album($agreeing);
        self::assertEquals(new ReleaseTags(null, '093624943327', ['9362-49433-2', 'W2 49433']), $this->matchTags($album, $agreeing)->ofAlbum($album, $songs));
        [$album, $songs] = self::album($differing);
        self::assertEquals(new ReleaseTags(), $this->matchTags($album, $differing)->ofAlbum($album, $songs));
        [$album, $songs] = self::album($placeholders);
        self::assertFalse($this->matchTags($album, $placeholders)->ofAlbum($album, $songs)->nameARelease());
    }

    /** @return iterable<string, array{string|\Throwable|null, string|null}> what the song's file holds and the ID found */
    public static function songs(): iterable
    {
        yield 'an ID' => [strtoupper(self::OTHER_ID), self::OTHER_ID];
        yield 'none' => [null, null];
        yield 'text that is no ID' => ['unknown', null];
        yield 'a file the reader fails on' => [new \RuntimeException('truncated'), null];
        yield 'a file outside the library' => [new LibraryMediaFileRefusedException('outside'), null];
    }

    #[DataProvider('songs')]
    public function testASongsFileNamesItsRecording(string|\Throwable|null $held, ?string $expected): void
    {
        $files = [is_string($held) ? new ExtractedMetadata()->setMbid($held) : $held];
        [$album, [$song]] = self::album($files);

        self::assertSame($expected, $this->matchTags($album, $files)->recordingIdOf($song));
    }

    /**
     * @param list<mixed> $files
     *
     * @return array{Album, list<Song>}
     */
    private static function album(array $files): array
    {
        $album = Album::create(Uuid::v7(), 'Long Bed', 'studio');

        return [$album, array_map(static fn (int $index): Song => Song::create($album->getId(), 'Song ' . $index, '/music/' . $index . '.flac', 1_000, 'audio/flac'), array_keys($files))];
    }

    /**
     * @param list<ExtractedMetadata|string|\Throwable|null> $files    what each holds; a string is a release ID
     * @param string|null                                    $realPath where every file really is; by default a path that does not exist
     */
    private function matchTags(Album $album, array $files, ?string $realPath = null): SongFileMatchTags
    {
        $resolver = $this->createStub(LibraryMediaFileResolverInterface::class);
        $resolver->method('resolve')->willReturnCallback(static function (Uuid $libraryId, string $path) use ($album, $files, $realPath): string {
            self::assertTrue($libraryId->equals($album->getLibraryId()));
            $held = $files[(int) basename($path, '.flac')];

            return $held instanceof LibraryMediaFileRefusedException ? throw $held : $realPath ?? '/real' . $path;
        });
        $reader = $this->createStub(MetadataContentReaderPortInterface::class);
        $reader->method('readMetadata')->willReturnCallback(function (string $path) use ($files): ExtractedMetadata {
            $this->read[] = $path;
            $held = $files[(int) basename($path, '.flac')];

            return match (true) {
                $held instanceof \Throwable => throw $held,
                $held instanceof ExtractedMetadata => $held,
                default => new ExtractedMetadata()->setMbAlbumId($held),
            };
        });

        $albums = $this->createStub(AlbumPortInterface::class);
        $albums->method('findByUuid')->willReturnCallback(static fn (Uuid $id): ?Album => $id->equals($album->getId()) ? $album : null);

        return new SongFileMatchTags($resolver, $albums, $reader, new NullLogger());
    }
}
