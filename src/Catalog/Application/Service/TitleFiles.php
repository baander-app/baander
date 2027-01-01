<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The files of a series or movie, and where they are now. A scan publishes each directory by itself, so an import of one
 * folder asks here what became of the title that had the folder before.
 */
#[Exclude]
final readonly class TitleFiles
{
    private const int AT_ONCE = 50;

    /**
     * @param string                                  $root     the folder of the library
     * @param list<array{path: string, hash: string}> $files    with their paths below it, copies included
     * @param Closure(string): string                 $folderOf the folder of the title to which a file at the path belongs
     */
    public function __construct(
        private LibraryMediaFilesInterface $media,
        private Uuid $library,
        private string $root,
        private array $files,
        private Closure $folderOf,
    ) {}

    /** Whether one of them is in the folder, or can be there on a drive that is not connected. */
    public function areIn(string $folder): bool
    {
        $inFolder = array_filter($this->files, fn (array $file): bool => ($this->folderOf)($file['path']) === $folder);
        foreach (array_chunk($inFolder, self::AT_ONCE) as $files) {
            $hashes = $this->media->findAvailableHashesByPaths($this->library, array_map($this->absolute(...), $files));
            $indexed = array_filter($files, fn (array $file): bool => ($hashes[$this->absolute($file)] ?? null) === $file['hash']);
            $paths = array_map($this->absolute(...), $indexed) |> array_values(...);
            $missing = $paths === [] ? [] : $this->media->markMissingUnavailable($this->library, $paths);
            if (array_any($paths, static fn (string $path): bool => !array_key_exists($path, $missing) || $missing[$path] !== null)) {
                return true;
            }
        }

        return false;
    }

    /** Another folder in which one of them is now. None when they were deleted, or the scan has not come to them yet. */
    public function folderBeside(string $folder): ?string
    {
        return $this->otherFolder($folder, []);
    }

    /**
     * The folder that got a new name, by a file of it at a path that the catalog does not have yet. A copy that it has says
     * nothing: it was there before the file in the folder was replaced.
     */
    public function renamedFolder(string $folder): ?string
    {
        return $this->otherFolder($folder, array_map($this->absolute(...), $this->files));
    }

    /** @param list<string> $recorded the paths that do not count */
    private function otherFolder(string $folder, array $recorded): ?string
    {
        foreach (array_column($this->files, 'hash') |> array_unique(...) as $hash) {
            foreach (array_diff($this->media->findAvailablePathsByHash($this->library, $hash), $recorded) as $path) {
                $found = ($this->folderOf)(substr($path, strlen($this->root) + 1));
                if ($found !== $folder && $this->media->markMissingUnavailable($this->library, [$path]) === []) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** @param array{path: string, hash: string} $file */
    private function absolute(array $file): string
    {
        return $this->root . '/' . $file['path'];
    }
}
