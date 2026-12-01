<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Storage;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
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

    public function testCacheCleanupDoesNotTreatTheDiscMenuRootAsAVideo(): void
    {
        $video = Uuid::v7()->toString();
        mkdir($this->root . '/' . $video);
        $this->files->directory($this->session);
        $resolver = new SegmentFileResolver($this->root);

        self::assertSame([$video], $resolver->getVideoDirectories());
        self::assertSame([$video], new TranscodeFileStorage($resolver)->getVideoDirectories());
    }
}
