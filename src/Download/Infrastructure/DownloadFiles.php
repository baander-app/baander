<?php

declare(strict_types=1);

namespace App\Download\Infrastructure;

use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Infrastructure\Worker\DownloadJobExecutor;
use App\Shared\Application\Service\OpenedFile;
use App\Shared\Domain\Model\PublicId;
use Closure;
use FilesystemIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/** The layout DownloadJobExecutor, DownloadEstimateExecutor and SourceVideoBytes write. */
#[AsAlias(DownloadFilesInterface::class)]
final readonly class DownloadFiles implements DownloadFilesInterface
{
    private const string ESTIMATES = 'estimates';
    private const string SOURCES = 'sources';
    private const string DISCARDED = 'discarded';
    private const int CHECKSUM_PIECE_BYTES = 8 << 20;

    private string $root;

    public function __construct(
        #[Autowire(env: 'CONVERT_STORAGE_PATH')]
        string $storagePath,
    ) {
        $this->root = rtrim($storagePath, '/') . '/downloads';
    }

    public function preparedFile(PublicId $download): string
    {
        return $this->root . '/' . $download->toString() . '/' . DownloadJobExecutor::FILE;
    }

    public function downloadDirectories(): array
    {
        $directories = [];
        foreach ($this->directories($this->root) as $name => $directory) {
            $work = $directory->getPathname() . '/work';
            $directories[$name] = max($directory->getMTime(), is_dir($work) && !is_link($work) ? (int) filemtime($work) : 0);
        }

        return $directories;
    }

    public function estimateDirectories(): array
    {
        return array_map(static fn (SplFileInfo $directory): int => $directory->getMTime(), $this->directories($this->root . '/' . self::ESTIMATES));
    }

    public function downloadBytes(PublicId $download): int
    {
        return self::bytes($this->root . '/' . $download->toString());
    }

    public function storedBytes(): int
    {
        return self::bytes($this->root);
    }

    public function discardDownload(PublicId $download): void
    {
        $this->discard($this->root . '/' . $download->toString());
    }

    public function discardEstimate(PublicId $estimate): void
    {
        $this->discard($this->root . '/' . self::ESTIMATES . '/' . $estimate->toString());
    }

    public function removeDiscarded(): void
    {
        $filesystem = new Filesystem();
        // Not the directory itself: Filesystem::remove() first renames a directory into a hidden one beside it, which
        // stays when the process is killed. Beside these it is in here, and the next run removes it.
        $filesystem->remove(self::entries($this->root . '/' . self::DISCARDED));
        foreach ([$this->root, $this->root . '/' . self::ESTIMATES] as $parent) {
            $filesystem->remove(array_filter(self::entries($parent), self::isLeftByRemoval(...)));
        }
    }

    private function discard(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->root . '/' . self::DISCARDED);
        // Within one file system, so this takes no time however large the files are.
        $filesystem->rename($directory, $this->root . '/' . self::DISCARDED . '/' . basename($directory) . '-' . bin2hex(random_bytes(6)));
    }

    /** @return list<string> the paths, hidden ones included */
    private static function entries(string $directory): array
    {
        return is_dir($directory) ? iterator_to_array(new FilesystemIterator($directory, FilesystemIterator::CURRENT_AS_PATHNAME | FilesystemIterator::SKIP_DOTS), false) : [];
    }

    /** Whether Filesystem::remove() gave the directory its name. */
    private static function isLeftByRemoval(string $path): bool
    {
        return preg_match('/^\.[\w-]{3}$/', basename($path)) === 1 && is_dir($path) && !is_link($path);
    }

    public function removeSourceIndexesOlderThan(int $seconds): int
    {
        $directory = $this->root . '/' . self::SOURCES;
        if (!is_dir($directory)) {
            return 0;
        }
        $before = time() - $seconds;
        $removed = 0;
        foreach (new FilesystemIterator($directory) as $index) {
            if ($index instanceof SplFileInfo && $index->isFile() && !$index->isLink() && $index->getExtension() === 'json' && $index->getMTime() < $before) {
                $removed += @unlink($index->getPathname()) ? 1 : 0;
            }
        }

        return $removed;
    }

    public function checksum(string $path, Closure $proceed): ?string
    {
        $opened = OpenedFile::at($path)
            ?? throw new RuntimeException(sprintf('The file "%s" cannot be read.', $path));
        $file = $opened->stream;
        try {
            $hash = hash_init('sha256');
            $read = 0;
            while (!feof($file)) {
                if (!$proceed($read, $opened->size)) {
                    return null;
                }
                $piece = fread($file, self::CHECKSUM_PIECE_BYTES);
                if ($piece === false) {
                    throw new RuntimeException(sprintf('The file "%s" could not be read to its end.', $path));
                }
                hash_update($hash, $piece);
                $read += strlen($piece);
            }

            return hash_final($hash);
        } finally {
            fclose($file);
        }
    }

    /** @return array<string, SplFileInfo> the directories named by a public ID, links left out, by name */
    private function directories(string $parent): array
    {
        if (!is_dir($parent)) {
            return [];
        }
        $directories = [];
        foreach (new FilesystemIterator($parent) as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isDir() && !$entry->isLink() && preg_match(PublicId::REGEX, $entry->getFilename()) === 1) {
                $directories[$entry->getFilename()] = $entry;
            }
        }

        return $directories;
    }

    private static function bytes(string $directory): int
    {
        if (!is_dir($directory)) {
            return 0;
        }
        $bytes = 0;
        // A run of a download may remove a file between its listing and its stat.
        foreach (new Finder()->files()->ignoreDotFiles(false)->ignoreUnreadableDirs()->in($directory) as $file) {
            $bytes += (int) @filesize($file->getPathname());
        }

        return $bytes;
    }
}
