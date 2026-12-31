<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Scanner;

use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\DTO\FolderState;
use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Infrastructure\Filesystem\AbsenceJudge;
use App\Shared\Application\Service\OpenedFile;
use App\Shared\Domain\ValueObject\MediaContainer;
use Closure;
use FilesystemIterator;
use Generator;
use Psr\Log\LoggerInterface;
use SplFileInfo;
use UnexpectedValueException;

final class DirectoryScanner implements DirectoryScannerPortInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int $discEntryLimit = DiscFolderMembers::ENTRY_LIMIT,
    ) {
    }

    /**
     * Recursively scan a library path for media files. A file symlink is followed only when its
     * target stays inside the library; directory symlinks are not descended.
     */
    public function scan(LibraryPath $path, ?Closure $checkpoint = null): DirectoryScan
    {
        return $this->discover($path, $checkpoint, false);
    }

    public function scanSources(LibraryPath $path, ?Closure $checkpoint = null): DirectoryScan
    {
        return $this->discover($path, $checkpoint, true);
    }

    public function missing(LibraryPath $path, array $paths): array
    {
        return AbsenceJudge::judge($path->toString(), $paths);
    }

    /** @return ($includeDiscs is true ? DirectoryScan<MediaFile|DiscCandidate> : DirectoryScan<MediaFile>) */
    private function discover(LibraryPath $path, ?Closure $checkpoint, bool $includeDiscs): DirectoryScan
    {
        // A long-running worker must not judge a retargeted link by PHP's cached real path.
        clearstatcache(true);
        $root = realpath($path->toString());
        if ($root === false || !is_dir($root)) {
            return new DirectoryScan($path->toString(), FolderState::Unreadable);
        }

        $files = [];
        $listed = false;
        $emptiedFolders = [];
        /** @var array<string, true> $unreadable */
        $unreadable = [];
        /** @var array<string, true> $discFolders */
        $discFolders = [];
        if ($includeDiscs) {
            $disc = $this->discFolder($root, $root, $unreadable, $discFolders);
            if ($unreadable !== []) {
                return new DirectoryScan($root, FolderState::Unreadable);
            }
            if ($disc !== null) {
                $checkpoint?->__invoke();

                return new DirectoryScan(
                    $root,
                    FolderState::Listed,
                    $disc instanceof DiscCandidateKind ? [new DiscCandidate($root, '.', $disc)] : [],
                    discFolders: array_keys($discFolders),
                );
            }
        }

        $descend = function (SplFileInfo $folder) use ($root, $includeDiscs, &$files, &$unreadable, &$discFolders): bool {
            // fsck keeps this folder on ext4 drives, closed to everybody but root; it never holds media.
            if ($folder->getFilename() === 'lost+found' && !$folder->isReadable()) {
                return false;
            }
            $disc = $includeDiscs ? $this->discFolder($folder->getPathname(), $root, $unreadable, $discFolders) : null;
            if ($disc instanceof DiscCandidateKind) {
                $files[] = new DiscCandidate(
                    $folder->getPathname(),
                    substr($folder->getPathname(), strlen($root) + 1),
                    $disc,
                );
            }

            // A refused backup is not descended: its walk may have read up to the entry limit already.
            return $disc === null;
        };

        foreach (self::walk($root, $descend, $unreadable) as $file) {
            $checkpoint?->__invoke();
            if (!$file->isFile()) {
                $exists = $file->isLink() || $file->isDir() ? true : AbsenceJudge::exists($file->getPathname());
                $listed = $listed || $exists === true;
                if ($exists === null) {
                    $unreadable[$file->getPath()] = true;
                }
                continue;
            }
            $listed = true;
            if ($file->getFilename() === DirectoryScan::EMPTIED_MARKER) {
                $emptiedFolders[] = $file->getPath();
                continue;
            }

            $extension = strtolower($file->getExtension());

            if (MediaContainer::forExtension($extension) === null
                && !MediaFile::isVideoSidecarExtension($extension)
                && !MediaFile::isPublicationExtension($extension)
                && !MediaFile::isBookExtension($extension)
                && !MediaFile::isAudiobookSidecarPath($file->getFilename())
                && !MediaFile::isPodcastSidecarPath($file->getFilename())
                && !($includeDiscs && $extension === 'iso')) {
                continue;
            }

            if (!self::contained($file, $root)) {
                // The index row of a file imported earlier through this link is then marked
                // unavailable by the scan: its real path left the library.
                $this->logger->warning('Skipping a file whose real path leaves the library: {path}', [
                    'path' => $file->getPathname(),
                ]);
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($root) + 1);

            if ($includeDiscs && $extension === 'iso') {
                $files[] = new DiscCandidate($file->getPathname(), $relativePath, DiscCandidateKind::IsoImage);
                continue;
            }

            $files[] = new MediaFile(
                $file->getPathname(),
                $relativePath,
                $extension,
                $file->getSize(),
                $file->getMTime(),
            );
        }

        return new DirectoryScan(
            $root,
            match (true) {
                $listed => FolderState::Listed,
                isset($unreadable[$root]) => FolderState::Unreadable,
                default => FolderState::Empty,
            },
            $files,
            array_map(
                static fn (string $folder): string => $folder === $root ? $path->toString() : $folder,
                array_keys($unreadable),
            ),
            array_keys($discFolders),
            $emptiedFolders,
        );
    }

    /**
     * Every entry below the folder, each folder before its own entries. A link to a folder is not
     * followed, and a folder that cannot be listed is recorded and passed over.
     *
     * @param Closure(SplFileInfo): bool $descend
     * @param array<string, true>        $unreadable
     *
     * @return Generator<int, SplFileInfo>
     */
    private static function walk(string $folder, Closure $descend, array &$unreadable): Generator
    {
        try {
            $entries = new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException) {
            $unreadable[$folder] = true;

            return;
        }
        foreach ($entries as $entry) {
            yield $entry;
            if ($entry->isDir() && !$entry->isLink() && $descend($entry)) {
                yield from self::walk($entry->getPathname(), $descend, $unreadable);
            }
        }
    }

    /**
     * Records the folder among $discFolders when its content decided, and among $unreadable when a
     * part of it that decides cannot be read.
     *
     * @param array<string, true> $unreadable
     * @param array<string, true> $discFolders
     *
     * @return DiscCandidateKind|DiscFolderRefusal|null the kind of a folder backup, why a complete one is
     *     refused, or null for a directory that is no complete backup, which the scan descends
     */
    private function discFolder(string $path, string $libraryRoot, array &$unreadable, array &$discFolders): DiscCandidateKind|DiscFolderRefusal|null
    {
        $name = strtoupper(basename($path));
        if ($name !== 'VIDEO_TS' && $name !== 'BDMV') {
            return null;
        }

        $kind = match ($name) {
            'VIDEO_TS' => $this->isDvdFolder($path) ? DiscCandidateKind::DvdFolder : null,
            'BDMV' => $this->isBlurayFolder($path) ? DiscCandidateKind::BlurayFolder : null,
        };
        $refusal = $kind === null ? null : DiscFolderMembers::refusal($path, $kind, $libraryRoot, $this->discEntryLimit);
        if ($kind === null || $refusal !== null) {
            $this->logger->warning('Incomplete, unsupported, unconfined or oversized disc folder: {path}', [
                'path' => $path,
                'member' => $refusal?->path,
                'reason' => $refusal?->reason,
            ]);
        }
        $undecided = match (true) {
            $refusal !== null => self::isUnreadable($refusal->path),
            $kind === null => self::holdsUnreadableHeader($path),
            default => false,
        };
        if ($undecided) {
            $unreadable[$path] = true;
        } else {
            $discFolders[$path] = true;
        }

        return $refusal ?? $kind;
    }

    private static function isUnreadable(string $path): bool
    {
        return is_dir($path)
            ? AbsenceJudge::state($path) === FolderState::Unreadable
            : AbsenceJudge::exists($path) === null;
    }

    /** Whether a header file of the disc folder is there, but its content cannot be read. */
    private static function holdsUnreadableHeader(string $path): bool
    {
        foreach (self::namedMembers($path, $path, '/\.(ifo|bdmv)$/Di') as $header) {
            if (is_file($header) && @filesize($header) > 0 && (OpenedFile::inside($path, $header)?->head(1) ?? '') === '') {
                return true;
            }
        }

        return false;
    }

    private function isDvdFolder(string $path): bool
    {
        if (!self::hasHeader($path . '/VIDEO_TS.IFO', $path, 'DVDVIDEO-VMG')) {
            return false;
        }
        foreach (self::namedMembers($path, $path, '/^VTS_[0-9]{2}_0\.IFO$/D') as $title) {
            $stream = substr($title, 0, -5) . '1.VOB';
            if (self::hasHeader($title, $path, 'DVDVIDEO-VTS') && self::readableMember($stream, $path) !== null) {
                return true;
            }
        }

        return false;
    }

    private function isBlurayFolder(string $path): bool
    {
        if (!self::hasHeader($path . '/index.bdmv', $path, 'INDX')
            || !self::hasHeader($path . '/MovieObject.bdmv', $path, 'MOBJ')) {
            return false;
        }
        $playlist = false;
        foreach (self::namedMembers($path . '/PLAYLIST', $path, '/^[0-9]{5}\.mpls$/D') as $member) {
            if (self::hasHeader($member, $path, 'MPLS')) {
                $playlist = true;
                break;
            }
        }
        if (!$playlist) {
            return false;
        }
        foreach (self::namedMembers($path . '/CLIPINF', $path, '/^[0-9]{5}\.clpi$/D') as $member) {
            $stream = $path . '/STREAM/' . basename($member, '.clpi') . '.m2ts';
            if (self::hasHeader($member, $path, 'HDMV') && self::readableMember($stream, $path) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<string> */
    private static function namedMembers(string $directory, string $root, string $pattern): iterable
    {
        $target = realpath($directory);
        if ($target === false || ($target !== $root && !str_starts_with($target, $root . '/'))
            || !is_dir($target) || !is_readable($target)) {
            return;
        }
        try {
            $entries = new FilesystemIterator($target, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException) {
            return;
        }
        foreach ($entries as $entry) {
            if (preg_match($pattern, $entry->getFilename()) === 1) {
                yield $entry->getPathname();
            }
        }
    }

    private static function hasHeader(string $path, string $root, string $header): bool
    {
        return OpenedFile::inside($root, $path)?->head(strlen($header)) === $header;
    }

    private static function readableMember(string $path, string $root): ?string
    {
        $target = realpath($path);
        if ($target === false || !str_starts_with($target, $root . '/') || !is_file($target) || !is_readable($target)) {
            return null;
        }

        return $target;
    }

    private static function contained(SplFileInfo $file, string $root): bool
    {
        $target = $file->getRealPath();

        return $target !== false && str_starts_with($target, $root . '/');
    }
}
