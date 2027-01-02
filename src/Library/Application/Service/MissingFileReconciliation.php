<?php

declare(strict_types=1);

namespace App\Library\Application\Service;

use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\FolderState;
use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\OpenedFile;
use App\Shared\Domain\ValueObject\MediaContainer;
use Closure;

/**
 * Decides which known files a scan may mark unavailable. An unplugged drive and a deleted
 * collection both show an empty folder, so only a file whose absence the storage confirms loses
 * its availability; the others keep their state, and the scan names their folders.
 */
final readonly class MissingFileReconciliation
{
    /** Each judgement reads the folders of its paths again. */
    private const int PATHS_PER_JUDGEMENT = 1000;

    public function __construct(
        private DirectoryScannerPortInterface $directories,
        private LibraryFileIndexRepositoryInterface $fileIndex,
        private JobCancellationCheckpointInterface $cancellation,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * An empty root is that of a new library, unless the library knows files.
     *
     * @param DirectoryScan<MediaFile|DiscCandidate> $scan
     * @param Closure(): bool                        $knowsFiles
     *
     * @throws LibraryRootUnavailableException
     */
    public function assertRootListed(Library $library, DirectoryScan $scan, Closure $knowsFiles): void
    {
        if ($scan->rootState === FolderState::Unreadable
            || ($scan->rootState === FolderState::Empty && $knowsFiles())) {
            throw LibraryRootUnavailableException::forScan($library->getPath()->toString());
        }
    }

    /**
     * Refuses a scan that found nothing the library knows. A drive that is not connected can leave a
     * folder that is not empty: it holds a file manager's `.directory`, or what a download program has
     * written there since. Only the owner can tell that from a collection that was removed or replaced
     * as a whole, and says so with DirectoryScan::EMPTIED_MARKER in the library's folder, or in the
     * folder below it that was emptied. One known song, video, publication, book or disc backup at its place, or under a
     * new name, shows that the drive is there. A file beside them, such as an .nfo or a poster, does
     * not: a program that manages the collection writes it again into the folder of a missing drive.
     *
     * Runs before the scan indexes a new file: the next scan would take that one for a known file.
     *
     * @param DirectoryScan<MediaFile|DiscCandidate> $scan
     * @param array<string, string>                  $knownHashes the hash of each available file by its path
     * @param list<string>                           $knownDiscs  the paths of the available disc backups
     *
     * @throws JobCancelledException
     * @throws LibraryScanClaimLostException
     * @throws LibraryRootUnavailableException
     */
    public function assertKnownFilesRemain(Library $library, DirectoryScan $scan, array $knownHashes, array $knownDiscs, ?LibraryScanLease $lease): void
    {
        $knownTitles = array_filter(
            $knownHashes,
            static fn (string $path): bool => self::isTitle($library, $path),
            ARRAY_FILTER_USE_KEY,
        );
        $known = $knownTitles + array_fill_keys($knownDiscs, '');
        if (array_any($scan->sources, static fn (MediaFile|DiscCandidate $source): bool => isset($known[self::pathOf($source)]))) {
            return;
        }
        $unexplained = array_filter(array_keys($known), static fn (string $path): bool => !$scan->wasEmptiedOnPurpose($path));
        $confirmed = false;
        foreach (array_chunk($unexplained, self::PATHS_PER_JUDGEMENT) as $paths) {
            $missing = $this->directories->missing($library->getPath(), $paths);
            if (count($missing) < count($paths)) {
                return;
            }
            $this->cancellation->check();
            $lease?->renew();
            $confirmed = $confirmed || in_array(null, $missing, true);
        }
        // When each file has a folder of its own in doubt, none of them loses its availability.
        if ($confirmed && !$this->holdsRenamedTitle($library, $scan, $knownTitles, $lease)) {
            throw LibraryRootUnavailableException::forUnknownContent($library->getPath()->toString());
        }
    }

    /**
     * Marks the unseen files unavailable whose absence is confirmed, or that now belong to a disc
     * backup. Each batch is judged directly before its transactions, so a drive that is disconnected
     * while the scan hashes files leaves the rest of the library as it is.
     *
     * @param DirectoryScan<MediaFile|DiscCandidate> $scan
     * @param list<string>                           $unseen available paths the scan did not see
     * @param list<string>                           $unread paths the scan saw, but could not read
     *
     * @return list<string> the folders that left a file in doubt
     *
     * @throws JobCancelledException
     * @throws LibraryScanClaimLostException
     * @throws LibraryRootUnavailableException when the library's folder is one of them
     */
    public function reconcile(Library $library, DirectoryScan $scan, array $unseen, array $unread, ?LibraryScanLease $lease): array
    {
        $this->cancellation->check();
        $folders = [];
        foreach (array_chunk($unseen, self::PATHS_PER_JUDGEMENT) as $paths) {
            $this->cancellation->check();
            [$gone, $inDoubt] = $this->judge($library, $scan, $paths);
            $folders += array_fill_keys($inDoubt, true);
            $lease?->renew();
            foreach (array_chunk($gone, LibraryFileIndexRepositoryInterface::PATHS_PER_TRANSACTION) as $part) {
                $this->transaction->run(function () use ($library, $part, $lease): void {
                    $lease?->guardWrite();
                    $this->fileIndex->markUnavailableByPaths($library->getId(), $part);
                });
            }
        }
        foreach (array_chunk($unread, self::PATHS_PER_JUDGEMENT) as $paths) {
            [, $inDoubt] = $this->judge($library, $scan, $paths);
            $folders += array_fill_keys($inDoubt, true);
            $lease?->renew();
        }
        $folders = array_keys($folders);
        self::assertRootNotInDoubt($library, $folders);

        return $folders;
    }

    /**
     * Judges paths without changing anything.
     *
     * @param DirectoryScan<MediaFile|DiscCandidate> $scan
     * @param list<string>                           $paths
     *
     * @return array{list<string>, array<string, string>} the paths whose file is gone, and the folder of each path in doubt
     */
    public function judge(Library $library, DirectoryScan $scan, array $paths): array
    {
        if ($paths === []) {
            return [[], []];
        }
        $missing = $this->directories->missing($library->getPath(), $paths);
        $inDoubt = array_filter($missing, is_string(...));

        return [
            array_filter(
                $paths,
                static fn (string $path): bool => !isset($inDoubt[$path])
                    && (array_key_exists($path, $missing) || $scan->belongsToDisc($path)),
            ) |> array_values(...),
            $inDoubt,
        ];
    }

    /**
     * @param DirectoryScan<MediaFile|DiscCandidate> $scan
     * @param array<string, string>                  $knownHashes
     */
    private function holdsRenamedTitle(Library $library, DirectoryScan $scan, array $knownHashes, ?LibraryScanLease $lease): bool
    {
        $hashes = array_fill_keys($knownHashes, true);
        $sizes = array_fill_keys($this->fileIndex->findAvailableSizesByLibrary($library->getId()), true);
        foreach ($scan->sources as $source) {
            // Only a file as large as a known one is worth reading whole, and empty files are all alike.
            if (!$source instanceof MediaFile || !self::isTitle($library, $source->getAbsolutePath()) || $source->getSize() === 0 || !isset($sizes[$source->getSize()])) {
                continue;
            }
            $this->cancellation->check();
            $lease?->renew();
            $hash = OpenedFile::inside($scan->root, $source->getAbsolutePath())?->hash('xxh3');
            if ($hash !== null && isset($hashes[$hash])) {
                return true;
            }
        }

        return false;
    }

    /** Whether the file can hold a title of the library; others, such as an .nfo or a poster, accompany one. */
    private static function isTitle(Library $library, string $path): bool
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return match ($library->getType()) {
            LibraryType::Publication => MediaFile::isPublicationExtension($extension),
            LibraryType::Book => MediaFile::isBookExtension(strtolower($extension)),
            LibraryType::Music, LibraryType::Podcast, LibraryType::Audiobook, LibraryType::Movie, LibraryType::TvShow => MediaContainer::forExtension($extension) !== null,
        };
    }

    private static function pathOf(MediaFile|DiscCandidate $source): string
    {
        return $source instanceof MediaFile ? $source->getAbsolutePath() : $source->absolutePath;
    }

    /**
     * @param array<string> $foldersInDoubt
     *
     * @throws LibraryRootUnavailableException
     */
    public static function assertRootNotInDoubt(Library $library, array $foldersInDoubt): void
    {
        $root = $library->getPath()->toString();
        if (in_array($root, $foldersInDoubt, true)) {
            throw LibraryRootUnavailableException::forScan($root);
        }
    }
}
