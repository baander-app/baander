<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metadata\Infrastructure\Reader;

use App\Catalog\Application\Service\FilePlace;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Metadata\Application\Exception\UnreadableMediaFileException;
use App\Metadata\Infrastructure\Matching\MatchingStrategy;
use App\Metadata\Infrastructure\Matching\Validator\AlbumValidator;
use App\Metadata\Infrastructure\Matching\Validator\ArtistValidator;
use App\Metadata\Infrastructure\Matching\Validator\SongValidator;
use App\Metadata\Infrastructure\Reader\MediaFileMetadata;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Support\Metadata\MetadataReaderFixture;
use Baander\MediaMetadata\FormatDetector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Tags and covers come from the file that was resolved, never from what its name leads to later. */
final class SwappedTaggedFileTest extends TestCase
{
    private const string TAGGED = __DIR__ . '/../../../../../packages/baander-media-metadata/tests/Fixtures/tagged-aac.m4a';

    private string $directory;
    private string $song;
    private bool $swapsOnceResolved = false;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/baander-swapped-tags-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/library', 0700, true);
        mkdir($this->directory . '/other', 0700);
        $this->song = $this->directory . '/library/song.m4a';
        copy(self::TAGGED, $this->song);
        copy(self::TAGGED, $this->directory . '/other/private.m4a');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAnImportReadsNoTagsThroughALink(): void
    {
        self::assertNotNull(MetadataReaderFixture::contentReader()->readMetadata($this->song)?->getTitle());

        $this->swap();

        self::assertNull(MetadataReaderFixture::contentReader()->readMetadata($this->song));
    }

    public function testExtractionOfAFileSwappedAfterItWasResolvedAnswersAsForAMissingOne(): void
    {
        $resolver = $this->createStub(LibraryMediaFileResolverInterface::class);
        $resolver->method('resolveInAnyLibrary')->willReturnCallback(function (string $path): string {
            if ($this->swapsOnceResolved) {
                $this->swap();
            }

            return $path;
        });
        $reader = new MediaFileMetadata(
            new FormatDetector(),
            MetadataReaderFixture::contentReader(),
            new MatchingStrategy(new ArtistValidator(), new AlbumValidator(), new SongValidator()),
            $resolver,
        );
        self::assertSame('m4a', $reader->extract($this->song)['format']);
        $this->swapsOnceResolved = true;

        $this->expectExceptionObject(UnreadableMediaFileException::missing());
        $reader->extract($this->song);
    }

    /** The scan imports a link that stays inside its library, and the readers take real paths. */
    public function testALinkInsideTheLibraryIsReadAtItsTarget(): void
    {
        $link = $this->directory . '/library/link.m4a';
        symlink('song.m4a', $link);
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('realPath')->willReturnOnConsecutiveCalls($this->song, null);

        self::assertSame($this->song, FilePlace::of($files, new Uuid(), $link));
        self::assertSame($link, FilePlace::of($files, new Uuid(), $link), 'A link that leaves the library is left to the reader, which refuses it.');
        self::assertSame($this->song, FilePlace::of($files, new Uuid(), $this->song));
        self::assertNull(MetadataReaderFixture::contentReader()->readMetadata($link));
    }

    private function swap(): void
    {
        unlink($this->song);
        symlink('../other/private.m4a', $this->song);
    }
}
