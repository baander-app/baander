<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Filesystem;

use App\Library\Application\Exception\KeptLibraryFolderException;
use App\Library\Application\Port\KeptLibraryFoldersInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\PublicId;
use FilesystemIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Touches nothing but folders directly below `podcasts` in the storage whose name is a public ID.
 * A link is never followed: in place of `podcasts` or of a library's folder it could lead out of the
 * storage, and inside a library's folder it goes as a link.
 */
final readonly class KeptLibraryFolders implements KeptLibraryFoldersInterface
{
    private const string FOLDER = 'podcasts';

    /** Deleting blocks the web worker that does it; it answers others between the steps. */
    private const int ENTRIES_PER_STEP = 20;
    private const float PAUSE_SECONDS = 0.005;

    private string $root;

    public function __construct(
        string $storagePath,
        private SleeperInterface $sleeper,
    ) {
        $this->root = rtrim($storagePath, '/') . '/' . self::FOLDER;
    }

    public function root(): LibraryPath
    {
        return new LibraryPath($this->root);
    }

    public function make(PublicId $library): void
    {
        clearstatcache();
        $folder = $this->folder($library);
        // The web server and the workers run as one user.
        if (is_link($this->root) || !@mkdir($folder, 0755, true)) {
            throw KeptLibraryFolderException::notMade($folder);
        }
    }

    public function all(): array
    {
        clearstatcache();
        if (is_link($this->root) || !is_dir($this->root)) {
            return [];
        }

        return array_filter(self::entries($this->root), self::isFolderOfALibrary(...))
            |> (static fn (array $folders): array => array_map(static fn (SplFileInfo $folder): PublicId => new PublicId($folder->getFilename()), $folders))
            |> array_values(...);
    }

    public function remove(PublicId $library): void
    {
        clearstatcache();
        $folder = new SplFileInfo($this->folder($library));
        if (!is_link($this->root) && self::isFolderOfALibrary($folder)) {
            $this->removeFolder($folder->getPathname());
        }
    }

    private function folder(PublicId $library): string
    {
        return $this->root . '/' . $library->toString();
    }

    private function removeFolder(string $folder): void
    {
        foreach (array_chunk(self::entries($folder), self::ENTRIES_PER_STEP) as $entries) {
            foreach ($entries as $entry) {
                if (self::isFolder($entry)) {
                    $this->removeFolder($entry->getPathname());
                } else {
                    self::unlessGone($entry->getPathname(), unlink(...));
                }
            }
            $this->sleeper->sleep(self::PAUSE_SECONDS);
        }
        self::unlessGone($folder, rmdir(...));
    }

    /**
     * Another process can clean up the same folder.
     *
     * @param callable(string): bool $delete
     */
    private static function unlessGone(string $path, callable $delete): void
    {
        if (!@$delete($path) && (is_link($path) || file_exists($path))) {
            throw KeptLibraryFolderException::notDeleted($path);
        }
    }

    /**
     * All at once: a folder that changes while it is read can leave entries out.
     *
     * @return list<SplFileInfo>
     */
    private static function entries(string $folder): array
    {
        try {
            return iterator_to_array(new FilesystemIterator($folder), false);
        } catch (UnexpectedValueException) {
            return [];
        }
    }

    private static function isFolderOfALibrary(SplFileInfo $entry): bool
    {
        return self::isFolder($entry) && preg_match(PublicId::REGEX, $entry->getFilename()) === 1;
    }

    private static function isFolder(SplFileInfo $entry): bool
    {
        return $entry->isDir() && !$entry->isLink();
    }
}
