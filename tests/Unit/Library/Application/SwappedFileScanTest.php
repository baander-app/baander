<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Application;

use App\Library\Application\MovieScanner;
use App\Library\Application\MusicScanner;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Scanner\DirectoryScanner;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use App\Transcode\Application\Port\DiscProbePortInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/** A scan reads its files after its walk. In between, somebody can replace one of them. */
final class SwappedFileScanTest extends TestCase
{
    private string $directory;
    private string $root;
    /** @var resource|null */
    private $release;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/baander-swapped-scan-' . bin2hex(random_bytes(8));
        $this->root = $this->directory . '/library';
        mkdir($this->root . '/Title', 0700, true);
        file_put_contents($this->directory . '/secret', 'the secret');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->release)) {
            proc_terminate($this->release, SIGKILL);
        }
        new Filesystem()->remove($this->directory);
    }

    /** @return iterable<string, array{LibraryType, bool}> */
    public static function swaps(): iterable
    {
        foreach ([LibraryType::Music, LibraryType::Movie] as $type) {
            yield $type->value . ', a link that leaves the library' => [$type, false];
            yield $type->value . ', a FIFO' => [$type, true];
        }
    }

    #[DataProvider('swaps')]
    public function testAFileSwappedAfterTheWalkIsSkippedWithoutBeingRead(LibraryType $type, bool $fifo): void
    {
        $extension = $type === LibraryType::Music ? 'flac' : 'mkv';
        $swapped = $this->root . '/Title/swapped.' . $extension;
        file_put_contents($swapped, 'the title');
        file_put_contents($this->root . '/Title/other.' . $extension, 'another title');
        $hashes = [];
        $index = $this->createStub(LibraryFileIndexRepositoryInterface::class);
        $index->method('upsert')->willReturnCallback(static function (Uuid $library, string $path, string $hash) use (&$hashes): void {
            $hashes[basename($path)] = $hash;
        });
        // The scan asks for its cancellation between the walk and the first file.
        $checkpoint = $this->createStub(JobCancellationCheckpointInterface::class);
        $checkpoint->method('check')->willReturnCallback(function () use ($swapped, $fifo): void {
            if (is_file($swapped) && !is_link($swapped)) {
                unlink($swapped);
                $fifo ? $this->fifo($swapped) : symlink('../../secret', $swapped);
            }
        });
        $arguments = [new DirectoryScanner(new NullLogger()), $index, new NullLogger(), $checkpoint, new PassThroughTransaction()];
        $scanner = $type === LibraryType::Music ? new MusicScanner(...$arguments) : new MovieScanner(...[
            ...$arguments,
            $this->createStub(DiscBackupObservationPortInterface::class),
            $this->createStub(DiscProbePortInterface::class),
        ]);
        $startedAt = hrtime(true);

        $result = $scanner->scan(Library::create('Media', new LibrarySlug('media'), new LibraryPath($this->root), $type, FilesystemType::Local));

        self::assertLessThan(2_000_000_000, hrtime(true) - $startedAt);
        self::assertSame(['other.' . $extension => hash('xxh3', 'another title')], $hashes);
        self::assertSame([1, 1], [$result->filesProcessed, $result->filesSkipped]);
    }

    /** Its reader would wait for ever, so a writer releases it after the test's limit. */
    private function fifo(string $path): void
    {
        posix_mkfifo($path, 0600);
        $process = proc_open(['sh', '-c', 'sleep 4; : > "$1"', 'sh', $path], [], $pipes);
        self::assertIsResource($process);
        $this->release = $process;
    }
}
