<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\MediaFile;
use App\Library\Domain\ValueObject\LibraryPath;
use Closure;

interface DirectoryScannerPortInterface
{
    /**
     * Walks the library's folder. A folder below it that cannot be read is skipped and reported in
     * the result, and so is the state of the library's folder itself.
     *
     * @param (Closure(): void)|null $checkpoint Called for each visited entry, including directories.
     * @return DirectoryScan<MediaFile>
     */
    public function scan(LibraryPath $path, ?Closure $checkpoint = null): DirectoryScan;

    /**
     * Disc folders are structural candidates and ISO images still require content identification.
     *
     * @param (Closure(): void)|null $checkpoint Called for each visited entry, including directories.
     * @return DirectoryScan<MediaFile|DiscCandidate>
     */
    public function scanSources(LibraryPath $path, ?Closure $checkpoint = null): DirectoryScan;

    /**
     * Judges now at which of the paths nothing is, and whether the storage confirms it. A path that
     * leads outside the library counts as missing, and so does a folder without entries.
     *
     * @param list<string> $paths absolute paths, as the scanner stored them
     *
     * @return array<string, string|null> each missing path in request order, with the folder that is
     *                                    missing, empty or unreadable and so leaves the path in doubt,
     *                                    or null when the absence is confirmed
     */
    public function missing(LibraryPath $path, array $paths): array;
}
