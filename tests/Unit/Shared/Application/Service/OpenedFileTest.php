<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Service;

use App\Shared\Application\Service\OpenedFile;
use App\Shared\Infrastructure\Filesystem\OpenedFileStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class OpenedFileTest extends TestCase
{
    private string $directory;
    private string $library;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/baander-opened-file-' . bin2hex(random_bytes(8));
        $this->library = $this->directory . '/library';
        mkdir($this->library . '/Album', 0700, true);
        file_put_contents($this->library . '/Album/song.mp3', 'the song');
        file_put_contents($this->directory . '/secret.key', 'the secret');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testOpensTheFileAtItsRealPath(): void
    {
        $file = OpenedFile::at($this->library . '/Album/song.mp3');

        self::assertNotNull($file);
        self::assertSame($this->library . '/Album/song.mp3', $file->place);
        self::assertSame(8, $file->size);
        self::assertSame('the song', $file->contents(8));
        self::assertNull($file->contents(7));
        self::assertSame('the', $file->head(3));
        self::assertSame(hash('xxh3', 'the song'), $file->hash('xxh3'));
        self::assertStringEndsWith('.mp3', $file->path());
        self::assertSame('the song', self::readByProgram($file));
        self::assertSame('the song', file_get_contents(OpenedFileStream::url($file)));
    }

    /** @param array<string, string> $links link => target, below the test's directory */
    #[DataProvider('pathsThatLeadElsewhere')]
    public function testARealPathThatLeadsElsewhereIsRefused(array $links, string $path, bool $staysInside): void
    {
        foreach ($links as $link => $target) {
            symlink($target, $this->directory . '/' . $link);
        }

        self::assertNull(OpenedFile::at($this->directory . '/' . $path));
        self::assertSame($staysInside ? 'the song' : null, OpenedFile::inside($this->library, $this->directory . '/' . $path)?->contents(100));
    }

    /** @return iterable<string, array{array<string, string>, string, bool}> */
    public static function pathsThatLeadElsewhere(): iterable
    {
        yield 'a link out of the library' => [['library/link.mp3' => '../secret.key'], 'library/link.mp3', false];
        yield 'a link to a file of the library' => [['library/link.mp3' => 'Album/song.mp3'], 'library/link.mp3', true];
        yield 'a folder that is a link' => [['library/Other' => 'Album'], 'library/Other/song.mp3', true];
        yield 'a folder that leads out of the library' => [['library/Out' => '..'], 'library/Out/secret.key', false];
        yield 'a link through /proc' => [['library/link.mp3' => '/proc/self/environ'], 'library/link.mp3', false];
        yield 'a missing file' => [[], 'library/missing.mp3', false];
        yield 'a folder' => [[], 'library/Album', false];
        yield 'an unusual path' => [[], "library/\0", false];
    }

    public function testAFifoIsRefusedAtOnce(): void
    {
        self::assertTrue(posix_mkfifo($this->library . '/pipe.mp3', 0600));
        $startedAt = hrtime(true);

        self::assertNull(OpenedFile::at($this->library . '/pipe.mp3'));
        self::assertNull(OpenedFile::inside($this->library, $this->library . '/pipe.mp3'));
        self::assertLessThan(1_000_000_000, hrtime(true) - $startedAt);
    }

    public function testAPathThatIsNotAbsoluteOpensNothing(): void
    {
        self::assertNull(OpenedFile::at('composer.json'));
        self::assertNull(OpenedFile::at('php://stdin'));
    }

    public function testASwapAfterTheOpenChangesNothing(): void
    {
        $path = $this->library . '/Album/song.mp3';
        $file = OpenedFile::at($path);
        self::assertNotNull($file);
        unlink($path);
        symlink('../../secret.key', $path);

        self::assertSame('the song', $file->contents(100));
        self::assertSame(hash('xxh3', 'the song'), $file->hash('xxh3'));
        self::assertSame('the song', self::readByProgram($file));
        self::assertSame('the song', file_get_contents(OpenedFileStream::url($file)));
        self::assertNull(OpenedFile::at($path));
    }

    public function testTheDescriptorIsTheFilesOwn(): void
    {
        $path = $this->library . '/Album/song.mp3';
        $first = OpenedFile::at($path);
        $second = OpenedFile::at($path);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first->path(), $second->path());

        // The first number now belongs to the secret.
        $freed = (string) readlink($first->path());
        unset($first);
        $secret = fopen($this->directory . '/secret.key', 'rb');

        self::assertSame($this->directory . '/secret.key', readlink($freed));
        self::assertSame('the song', self::readByProgram($second));
        self::assertIsResource($secret);
    }

    public function testAStreamUrlDiesWithItsFile(): void
    {
        $file = OpenedFile::at($this->library . '/Album/song.mp3');
        self::assertNotNull($file);
        $url = OpenedFileStream::url($file);

        self::assertStringEndsWith($this->library . '/Album/song.mp3', $url);
        self::assertTrue(is_file($url) && is_readable($url));
        self::assertSame(8, filesize($url));
        $stream = fopen($url, 'rb');
        self::assertIsResource($stream);
        self::assertSame(0, fseek($stream, -4, SEEK_END));
        self::assertSame('song', fread($stream, 100));
        self::assertTrue(feof($stream));
        fclose($stream);
        unset($file);
        clearstatcache(true, $url);

        self::assertFalse(is_file($url));
        self::assertFalse(@file_get_contents($url));
    }

    /** A drive that ignores letter case names a file as whoever looked it up first spelled it. */
    #[RunInSeparateProcess]
    public function testAFileIsFoundWhenTheKernelSpellsItsFolderDifferently(): void
    {
        eval(<<<'PHP'
            namespace App\Shared\Application\Service;

            function readlink(string $path): string|false
            {
                return str_replace('/library/', '/LIBRARY/', \readlink($path));
            }

            function stat(string $path): array|false
            {
                return \stat(str_replace('/LIBRARY', '/library', $path));
            }
            PHP);
        $path = $this->library . '/Album/song.mp3';

        self::assertSame($this->directory . '/LIBRARY/Album/song.mp3', OpenedFile::inside($this->library, $path)?->place);
        self::assertSame($this->directory . '/LIBRARY/Album/song.mp3', OpenedFile::inside($this->library . '/Album', $path)?->place);
        self::assertSame('the song', OpenedFile::at($path)?->contents(100));
    }

    /** On other drives, two names that differ by letter case are two folders. */
    public function testAFolderWhoseNameDiffersByLetterCaseIsAnotherFolder(): void
    {
        $other = $this->directory . '/LIBRARY';
        self::assertTrue(mkdir($other));
        file_put_contents($other . '/other.mp3', 'another library');
        symlink('../LIBRARY/other.mp3', $this->library . '/other.mp3');

        self::assertNull(OpenedFile::inside($this->library, $this->library . '/other.mp3'));
        self::assertNull(OpenedFile::at($this->library . '/other.mp3'));
        self::assertNotNull(OpenedFile::inside($other, $other . '/other.mp3'));
    }

    public function testTheStreamOfAFileThatShrankEnds(): void
    {
        $path = $this->library . '/Album/song.mp3';
        $file = OpenedFile::at($path);
        self::assertNotNull($file);
        $stream = fopen(OpenedFileStream::url($file), 'rb');
        $writer = fopen($path, 'r+b');
        self::assertIsResource($stream);
        self::assertIsResource($writer);
        ftruncate($writer, 3);

        $read = '';
        for ($attempt = 0; $attempt < 10 && !feof($stream); ++$attempt) {
            $read .= fread($stream, 100);
        }
        self::assertSame('the', $read);
        self::assertTrue(feof($stream));
        self::assertSame(0, fseek($stream, 1));
        self::assertFalse(feof($stream));
        self::assertSame('he', fread($stream, 100));
    }

    public function testAFileShorterThanWhenItWasOpenedHasNoDigest(): void
    {
        $path = $this->library . '/Album/song.mp3';
        $file = OpenedFile::at($path);
        self::assertNotNull($file);
        $handle = fopen($path, 'r+b');
        self::assertIsResource($handle);
        ftruncate($handle, 3);

        self::assertNull($file->hash('xxh3'));
    }

    /** What a program reads that inherits the descriptor. */
    private static function readByProgram(OpenedFile $file): string
    {
        $process = proc_open(['cat', $file->path()], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $contents = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $contents;
    }
}
