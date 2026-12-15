<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Scanner;

use App\Library\Application\DTO\MediaFile;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Shared\Domain\ValueObject\MediaContainer;
use Closure;
use FilesystemIterator;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveCallbackFilterIterator;
use RecursiveIteratorIterator;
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
     *
     * @return MediaFile[]
     */
    public function scan(LibraryPath $path, ?Closure $checkpoint = null, bool $unreadableRootIsEmpty = false): array
    {
        return $this->discover($path, $checkpoint, $unreadableRootIsEmpty, false);
    }

    /** @return list<MediaFile|DiscCandidate> */
    public function scanSources(LibraryPath $path, ?Closure $checkpoint = null, bool $unreadableRootIsEmpty = false): array
    {
        return $this->discover($path, $checkpoint, $unreadableRootIsEmpty, true);
    }

    /** @return ($includeDiscs is true ? list<MediaFile|DiscCandidate> : list<MediaFile>) */
    private function discover(
        LibraryPath $path,
        ?Closure $checkpoint,
        bool $unreadableRootIsEmpty,
        bool $includeDiscs,
    ): array {
        // A long-running worker must not judge a retargeted link by PHP's cached real path.
        clearstatcache(true);
        $realPath = realpath($path->toString());

        if ($realPath === false || !is_dir($realPath)) {
            return [];
        }

        $files = [];

        try {
            $root = new RecursiveDirectoryIterator($realPath, RecursiveDirectoryIterator::SKIP_DOTS);
        } catch (UnexpectedValueException $error) {
            if (!$unreadableRootIsEmpty) {
                throw $error;
            }

            return [];
        }
        if ($includeDiscs) {
            $disc = $this->discFolder($realPath, $realPath);
            if ($disc instanceof DiscFolderRefusal) {
                return [];
            }
            if ($disc !== null) {
                $checkpoint?->__invoke();

                return [new DiscCandidate($realPath, '.', $disc)];
            }
            $root = new RecursiveCallbackFilterIterator($root, function (SplFileInfo $entry) use ($realPath, $checkpoint, &$files): bool {
                if (!$entry->isDir() || $entry->isLink()) {
                    return true;
                }
                $disc = $this->discFolder($entry->getPathname(), $realPath);
                if ($disc === null) {
                    return true;
                }
                // A refused backup is not descended: its walk may have read up to the entry limit already.
                if ($disc instanceof DiscFolderRefusal) {
                    return false;
                }
                $checkpoint?->__invoke();
                $files[] = new DiscCandidate(
                    $entry->getPathname(),
                    substr($entry->getPathname(), strlen($realPath) + 1),
                    $disc,
                );

                return false;
            });
        }
        $iterator = new RecursiveIteratorIterator($root, RecursiveIteratorIterator::SELF_FIRST);

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $checkpoint?->__invoke();
            if (!$file->isFile()) {
                continue;
            }

            $extension = strtolower($file->getExtension());

            if (MediaContainer::forExtension($extension) === null
                && !MediaFile::isVideoSidecarExtension($extension)
                && !($includeDiscs && $extension === 'iso')) {
                continue;
            }

            if (!self::contained($file, $realPath)) {
                // The index row of a file imported earlier through this link is then marked
                // unavailable by the scan, as for any indexed path the scan no longer finds.
                $this->logger->warning('Skipping a file whose real path leaves the library: {path}', [
                    'path' => $file->getPathname(),
                ]);
                continue;
            }

            $relativePath = substr($file->getPathname(), strlen($realPath) + 1);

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

        return $files;
    }

    /**
     * @return DiscCandidateKind|DiscFolderRefusal|null the kind of a folder backup, why a complete one is
     *     refused, or null for a directory that is no complete backup, which the scan descends
     */
    private function discFolder(string $path, string $libraryRoot): DiscCandidateKind|DiscFolderRefusal|null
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

        return $refusal ?? $kind;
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
        $target = self::readableMember($path, $root);

        return $target !== null && @file_get_contents($target, false, null, 0, strlen($header)) === $header;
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
