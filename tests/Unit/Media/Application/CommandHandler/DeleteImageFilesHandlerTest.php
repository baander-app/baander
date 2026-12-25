<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Application\CommandHandler;

use App\Media\Application\Command\DeleteImageFilesCommand;
use App\Media\Application\CommandHandler\DeleteImageFilesHandler;
use App\Media\Infrastructure\Storage\FlysystemStorage;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class DeleteImageFilesHandlerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-image-files-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testDeletesTheFilesAndTheirDerivativesAndNothingElse(): void
    {
        $gone = ['album/one.jpg', 'album/one.webp', 'album/one_thumb.webp', 'album/one_large.webp', 'album/three.webp', 'album/three_small.webp'];
        $kept = ['album/two.jpg', 'album/two.webp', 'album/one_other.webp'];
        foreach ([...$gone, ...$kept] as $file) {
            (new Filesystem())->dumpFile($this->directory . '/' . $file, 'image');
        }
        $outside = $this->directory . '-outside.jpg';
        file_put_contents($outside, 'image');
        $handler = new DeleteImageFilesHandler(new FlysystemStorage($this->directory), new NullLogger());

        try {
            // The first path leaves the storage and the second is gone already; the others go on.
            $handler(new DeleteImageFilesCommand(['../' . basename($outside), 'album/missing.jpg', 'album/one.jpg', 'album/three.webp']));

            self::assertFileExists($outside);
        } finally {
            unlink($outside);
        }
        foreach ($gone as $file) {
            self::assertFileDoesNotExist($this->directory . '/' . $file);
        }
        foreach ($kept as $file) {
            self::assertFileExists($this->directory . '/' . $file);
        }
    }
}
