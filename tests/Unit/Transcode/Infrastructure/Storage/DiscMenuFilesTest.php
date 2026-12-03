<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Storage;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Storage\WorkerOwnedTreeRemovalException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DiscMenuFilesTest extends TestCase
{
    private string $root;
    private Uuid $session;
    private DiscMenuFiles $files;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-disc-menu-files-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->session = Uuid::v7();
        $this->files = new DiscMenuFiles($this->root);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testEveryFileOfASessionLivesInItsOwnDirectoryBelowTheDiscMenuRoot(): void
    {
        $directory = $this->root . '/disc-menus/' . $this->session->toString();

        self::assertSame($directory . '/cell-3.mpg', $this->files->cellPath($this->session, 3));
        self::assertSame($directory . '/presentation-12.mp4', $this->files->presentationPath($this->session, 12));
        self::assertSame($directory . '/overlay-7.png', $this->files->overlayPath($this->session, 7));
        self::assertDirectoryDoesNotExist($directory, 'Resolving a path creates nothing.');

        self::assertSame($directory, $this->files->directory($this->session));
        self::assertDirectoryExists($directory);
        self::assertSame($directory, $this->files->directory($this->session));
    }

    public function testRemovingASessionDeletesOnlyItsDirectory(): void
    {
        $other = Uuid::v7();
        file_put_contents($this->files->directory($this->session) . '/presentation-1.mp4', 'menu');
        file_put_contents($this->files->directory($other) . '/presentation-1.mp4', 'other menu');

        $this->files->remove($this->session);
        $this->files->remove($this->session);

        self::assertDirectoryDoesNotExist($this->root . '/disc-menus/' . $this->session->toString());
        self::assertFileExists($this->files->presentationPath($other, 1));
    }

    /** @return iterable<string, array{int}> */
    public static function invalidNumbers(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    #[DataProvider('invalidNumbers')]
    public function testFileNumbersArePositive(int $number): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->files->presentationPath($this->session, $number);
    }

    public function testTheSessionsOnDiskAreThoseWithADirectoryOrAScratch(): void
    {
        $scratchOnly = Uuid::v7();
        file_put_contents($this->files->directory($this->session) . '/cell-1.mpg', str_repeat('c', 7));
        mkdir($this->files->scratchDirectory($this->session) . '/bdj', 0700);
        file_put_contents($this->files->scratchDirectory($this->session) . '/bdj/cache', str_repeat('s', 5));
        file_put_contents($this->files->scratchDirectory($scratchOnly) . '/cache', 'abc');
        mkdir($this->root . '/disc-menus/not-a-session');
        symlink($this->root . '/disc-menus/not-a-session', $this->root . '/disc-menus/' . Uuid::v7()->toString());
        touch($this->root . '/disc-menus/' . Uuid::v7()->toString());

        self::assertEqualsCanonicalizing(
            [$this->session->toString(), $scratchOnly->toString()],
            array_map(static fn (Uuid $id): string => $id->toString(), $this->files->sessionIds()),
            'Only real directories named by a session ID count, each session once.',
        );
        self::assertSame(12, $this->files->bytes($this->session), 'The scratch counts with the session.');
        self::assertSame(3, $this->files->bytes($scratchOnly));
        self::assertSame(0, $this->files->bytes(Uuid::v7()));
    }

    public function testAScratchWithDirectoriesTheRuntimeMadeUnlistableIsMeasuredAndRemoved(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Directory modes do not bind root.');
        }
        $scratch = $this->files->scratchDirectory($this->session);
        mkdir($scratch . '/unreadable');
        file_put_contents($scratch . '/unreadable/class-cache', 'abcd');
        chmod($scratch . '/unreadable', 0o300);
        mkdir($scratch . '/unsearchable');
        file_put_contents($scratch . '/unsearchable/store', 'ef');
        chmod($scratch . '/unsearchable', 0o600);

        self::assertSame(6, $this->files->bytes($this->session));
        $this->files->remove($this->session);

        self::assertDirectoryDoesNotExist($scratch);
    }

    public function testASessionDirectoryThatStaysDoesNotKeepTheScratchAndIsReported(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('Directory modes do not bind root.');
        }
        file_put_contents($this->files->directory($this->session) . '/presentation-1.mp4', 'menu');
        $scratch = $this->files->scratchDirectory($this->session);
        file_put_contents($scratch . '/store', 'bdj');
        chmod($this->root . '/disc-menus', 0o500);

        try {
            $this->files->remove($this->session);
            self::fail('A session directory that stays is reported.');
        } catch (WorkerOwnedTreeRemovalException $failure) {
            self::assertSame($this->root . '/disc-menus/' . $this->session->toString(), $failure->root);
        } finally {
            chmod($this->root . '/disc-menus', 0o700);
        }
        self::assertDirectoryDoesNotExist($scratch);
    }

    public function testNoDiscMenuRootMeansNoSessionsOnDisk(): void
    {
        self::assertSame([], $this->files->sessionIds());
    }

    public function testCacheCleanupDoesNotTreatTheDiscMenuRootsAsVideos(): void
    {
        $video = Uuid::v7()->toString();
        mkdir($this->root . '/' . $video);
        $this->files->directory($this->session);
        $this->files->scratchDirectory($this->session);
        $resolver = new SegmentFileResolver($this->root);

        self::assertSame([$video], $resolver->getVideoDirectories());
        self::assertSame([$video], new TranscodeFileStorage($resolver)->getVideoDirectories());
    }
}
