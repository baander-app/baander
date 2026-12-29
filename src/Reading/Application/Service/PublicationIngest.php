<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryFilesImport;
use App\Library\Application\Port\LibraryFilesIngestInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Port\LibraryMediaFileVerdict;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Imports the PDF files of a library of publications. Each batch is read before its transaction,
 * because the PDF programs take seconds; the transaction then checks that the files are still those
 * the scan saw.
 */
final readonly class PublicationIngest implements LibraryFilesIngestInterface
{
    /** Few enough that a delete with files, which waits for the batch, does not wait long. */
    private const int BATCH_SIZE = 10;

    public function __construct(
        private PublicationRepositoryInterface $publications,
        private IssueFileReader $reader,
        private IssueCoverStore $covers,
        private IssueFiling $filing,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    public function imports(string $libraryType): bool
    {
        return $libraryType === LibraryType::Publication->value;
    }

    public function titled(Uuid $libraryId, array $files): array
    {
        $byPath = array_column($files, null, 'absolutePath');
        $paths = $this->publications->findCopiesByPaths($libraryId, array_keys($byPath));
        $sameContents = $this->publications->findCopiesByHashes($libraryId, array_column($files, 'hash'));
        $hashes = array_map(static fn (IssueCopy $copy): string => $copy->getHash(), $sameContents);

        return array_filter(
            $byPath,
            static fn (DiscoveredFile $file): bool => isset($paths[$file->absolutePath]) || in_array($file->hash, $hashes, true),
        );
    }

    public function import(Uuid $libraryId, string $libraryType, array $files): LibraryFilesImport
    {
        $failures = [];
        $imported = [];
        foreach (array_chunk($files, self::BATCH_SIZE) as $batch) {
            [$prepared, $failed] = $this->prepare($libraryId, $batch);
            array_push($failures, ...$failed);
            $written = $prepared === [] ? [] : $this->write($libraryId, $prepared);
            if ($written === null) {
                return new LibraryFilesImport($imported, $failures, held: true);
            }
            array_push($imported, ...$written);
        }

        return new LibraryFilesImport($imported, $failures);
    }

    /**
     * @param list<DiscoveredFile> $batch
     *
     * @return array{list<PreparedIssueFile>, list<array{path: string, error: string}>}
     */
    private function prepare(Uuid $libraryId, array $batch): array
    {
        $paths = array_map(static fn (DiscoveredFile $file): string => $file->absolutePath, $batch);
        $current = $this->mediaFiles->findAvailableHashesByPaths($libraryId, $paths);
        $atPath = $this->publications->findCopiesByPaths($libraryId, $paths);
        $withHash = $this->publications->findCopiesByHashes($libraryId, array_column($batch, 'hash'));

        $prepared = [];
        $failures = [];
        foreach ($batch as $file) {
            if (($current[$file->absolutePath] ?? null) !== $file->hash) {
                continue;
            }
            try {
                $copy = $atPath[$file->absolutePath] ?? array_find(
                    $withHash,
                    fn (IssueCopy $copy): bool => $copy->getHash() === $file->hash && $this->movedTo($libraryId, $copy, $file),
                );
                $prepared[] = $this->prepareFile($libraryId, $file, $copy);
            } catch (Throwable $failure) {
                $this->logger->warning('Failed to read a publication', ['path' => $file->absolutePath, 'exception' => $failure]);
                $failures[] = ['path' => $file->absolutePath, 'error' => $failure->getMessage()];
            }
        }

        return [$prepared, $failures];
    }

    private function prepareFile(Uuid $libraryId, DiscoveredFile $file, ?IssueCopy $copy): PreparedIssueFile
    {
        // A file that could not be read is read again: its server may have learned to since.
        if ($copy !== null && $copy->getHash() === $file->hash && $copy->getContents()->condition === CopyCondition::Readable) {
            return new PreparedIssueFile($file, $copy->getId(), read: null, cover: null);
        }
        $path = $this->mediaFiles->realPath($libraryId, $file->absolutePath)
            ?? throw new RuntimeException('The file left the folder of its library.');
        $read = $this->reader->read($path);

        return new PreparedIssueFile(
            $file,
            $copy?->getId(),
            $read,
            $read->coverJpeg === null ? null : $this->covers->prepare($libraryId, $read->coverJpeg),
        );
    }

    /**
     * @param non-empty-list<PreparedIssueFile> $prepared
     *
     * @return list<string>|null the imported paths, or null while a delete with files holds the library
     */
    private function write(Uuid $libraryId, array $prepared): ?array
    {
        $covers = array_filter(array_column($prepared, 'cover'));
        try {
            $filed = $this->transaction->run(function () use ($libraryId, $prepared): ?array {
                if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                    return null;
                }
                $this->publications->lockLibrary($libraryId);
                $hashes = $this->mediaFiles->lockAvailableHashesByPathsForImport(
                    $libraryId,
                    array_map(static fn (PreparedIssueFile $entry): string => $entry->file->absolutePath, $prepared),
                );
                $current = array_filter(
                    $prepared,
                    static fn (PreparedIssueFile $entry): bool => ($hashes[$entry->file->absolutePath] ?? null) === $entry->file->hash,
                );

                return [
                    'paths' => array_map(static fn (PreparedIssueFile $entry): string => $entry->file->absolutePath, array_values($current)),
                    'covers' => array_filter(array_column($current, 'cover')),
                    'replaced' => array_map(
                        fn (PreparedIssueFile $entry): ?Uuid => $this->filing->file($libraryId, $entry),
                        array_values($current),
                    ),
                ];
            });
        } catch (Throwable $failure) {
            array_walk($covers, $this->covers->discard(...));

            throw $failure;
        }

        foreach ($covers as $cover) {
            if (!in_array($cover, $filed['covers'] ?? [], true)) {
                $this->covers->discard($cover);
            }
        }
        foreach (array_filter($filed['replaced'] ?? []) as $coverImageId) {
            $this->covers->remove($coverImageId);
        }

        return $filed['paths'] ?? null;
    }

    /**
     * Whether the copy is this file under its earlier name. While the file at the old path is still
     * there, or its folder may only be disconnected, both are copies.
     */
    private function movedTo(Uuid $libraryId, IssueCopy $copy, DiscoveredFile $file): bool
    {
        $inspection = $this->mediaFiles->inspect($libraryId, [$copy->getPath()]);

        return $inspection->rootAvailable
            && ($inspection->files[0]->verdict === LibraryMediaFileVerdict::Missing
                || $this->mediaFiles->answersToOldName($libraryId, $copy->getPath(), $file->absolutePath));
    }
}
