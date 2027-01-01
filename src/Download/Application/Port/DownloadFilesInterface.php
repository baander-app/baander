<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

use App\Shared\Domain\Model\PublicId;
use Closure;
use RuntimeException;

/**
 * The download storage under the convert storage: a directory per download, named by its public
 * ID, that holds its work and its prepared file; a directory per measured estimate under
 * `estimates`; the cached byte indexes of the sources under `sources`; and what is to be removed
 * under `discarded`.
 */
interface DownloadFilesInterface
{
    /** Where a conversion's prepared file lives, whether or not it exists. */
    public function preparedFile(PublicId $download): string;

    /**
     * The download directories, each with the last time it or its work directory changed, in epoch
     * seconds. A link or an entry not named by a public ID is not a download's and is left out.
     *
     * @return array<string, int> the time by the directory's public ID
     */
    public function downloadDirectories(): array;

    /**
     * The estimate directories, each with the last time it changed, in epoch seconds.
     *
     * @return array<string, int> the time by the directory's public ID
     */
    public function estimateDirectories(): array;

    /** The bytes the download's directory holds, its work included; 0 when it has none. */
    public function downloadBytes(PublicId $download): int;

    /** The bytes the whole download storage holds. */
    public function storedBytes(): int;

    /** Puts the download's directory aside at once. Its bytes go with removeDiscarded(), and a retry starts with an empty one. */
    public function discardDownload(PublicId $download): void;

    /** Puts the estimate's directory aside, as discardDownload() does. */
    public function discardEstimate(PublicId $estimate): void;

    /** Removes what was put aside, also what a run left that was killed while it removed files. */
    public function removeDiscarded(): void;

    /**
     * Removes the cached source byte indexes not written for the given seconds; a later sample or
     * encode of the source indexes it again.
     *
     * @return int how many it removed
     */
    public function removeSourceIndexesOlderThan(int $seconds): int;

    /**
     * The file's SHA-256 in lowercase hex, read in pieces. Before each piece it asks whether to go
     * on, with the bytes read so far and the file's size.
     *
     * @param string                  $path    the file's real path; a link on it makes the file unreadable
     * @param Closure(int, int): bool $proceed
     *
     * @return ?string null when asked to stop
     *
     * @throws RuntimeException when the file cannot be read
     */
    public function checksum(string $path, Closure $proceed): ?string;
}
