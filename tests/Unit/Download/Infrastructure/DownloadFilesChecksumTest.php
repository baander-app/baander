<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Infrastructure;

use App\Download\Infrastructure\DownloadFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class DownloadFilesChecksumTest extends TestCase
{
    public function testAnOriginalSwappedForALinkHasNoChecksum(): void
    {
        $directory = realpath(sys_get_temp_dir()) . '/baander-checksum-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $film = $directory . '/film.mkv';
        file_put_contents($film, 'the film');
        file_put_contents($directory . '/secret', 'the secret');
        $files = new DownloadFiles($directory);
        try {
            self::assertSame(hash('sha256', 'the film'), $files->checksum($film, static fn (int $read, int $size): bool => $size === 8));
            unlink($film);
            symlink('secret', $film);

            $this->expectExceptionObject(new RuntimeException(sprintf('The file "%s" cannot be read.', $film)));
            $files->checksum($film, static fn (): bool => true);
        } finally {
            new Filesystem()->remove($directory);
        }
    }
}
