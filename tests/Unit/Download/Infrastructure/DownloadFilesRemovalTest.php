<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Infrastructure;

use App\Download\Infrastructure\DownloadFiles;
use App\Shared\Domain\Model\PublicId;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DownloadFilesRemovalTest extends TestCase
{
    private const int FILES = 20_000;

    private string $storage;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-removal-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storage);
    }

    public function testTheNextRunRemovesWhatAKilledOneLeft(): void
    {
        $files = new DownloadFiles($this->storage);
        $download = new PublicId();
        $directory = "{$this->storage}/downloads/{$download->toString()}";
        $this->fill("{$directory}/work", self::FILES);
        $files->discardDownload($download);
        self::assertDirectoryDoesNotExist($directory);

        $this->killWhileItRemoves();
        self::assertGreaterThan(0, $files->storedBytes(), 'The child was killed before it had removed everything.');

        $files->removeDiscarded();

        self::assertSame(0, $files->storedBytes());
        self::assertSame(['discarded'], array_diff((array) scandir("{$this->storage}/downloads"), ['.', '..']) |> array_values(...));
    }

    public function testWhatOtherRemovalsLeftBesideTheDownloadsGoesToo(): void
    {
        $files = new DownloadFiles($this->storage);
        $root = "{$this->storage}/downloads";
        $kept = new PublicId()->toString();
        foreach (["{$root}/.aB3/d/work", "{$root}/estimates/._-9/d", "{$root}/{$kept}", "{$root}/.hidden"] as $directory) {
            $this->fill($directory, 1);
        }

        $files->removeDiscarded();

        self::assertDirectoryDoesNotExist("{$root}/.aB3");
        self::assertDirectoryDoesNotExist("{$root}/estimates/._-9");
        self::assertFileExists("{$root}/{$kept}/0");
        self::assertFileExists("{$root}/.hidden/0");
    }

    private function fill(string $directory, int $files): void
    {
        new Filesystem()->mkdir($directory);
        for ($number = 0; $number < $files; ++$number) {
            file_put_contents("{$directory}/{$number}", 'x');
        }
    }

    private function killWhileItRemoves(): void
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/Download/remove-discarded.php', $this->storage], [], $pipes);
        self::assertIsResource($process);
        $root = "{$this->storage}/downloads";
        $deadline = microtime(true) + 30;
        // The name of the directory changes before the first file goes.
        while (glob("{$root}/discarded/*") !== [] && microtime(true) < $deadline) {
            usleep(100);
        }
        proc_terminate($process, 9);
        while (proc_get_status($process)['running']) {
            usleep(100);
        }
        proc_close($process);
    }
}
