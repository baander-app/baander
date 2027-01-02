<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryFilesImport;
use App\Library\Application\Port\LibraryFilesIngestInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Reading\Application\DTO\FiledIssueFile;
use App\Reading\Application\DTO\IssueFileOutcome;
use App\Reading\Application\DTO\PreparedIssueFile;
use App\Reading\Application\Exception\UnreadableIssueFileException;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Domain\Model\IssueCopy;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * Imports the PDF files and comics of a library of publications, each in a transaction of its own. A file is
 * read before its transaction, because the programs take seconds; the transaction then decides
 * which copy the file is, since another import can have changed the copies in between.
 */
final readonly class PublicationIngest implements LibraryFilesIngestInterface
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private IssueFileReader $reader,
        private IssueCoverStore $covers,
        private IssueFiling $filing,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
        private MessageBusInterface $bus,
        private LanguageRound $languages,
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
        $imported = [];
        $failures = [];
        foreach ($files as $file) {
            try {
                $prepared = $this->prepare($libraryId, $file);
                $outcome = $this->write($libraryId, $prepared);
                if ($outcome === IssueFileOutcome::Unread) {
                    // Another import took the copy whose contents this file was to keep.
                    $outcome = $this->write($libraryId, $this->read($libraryId, $prepared));
                }
            } catch (UnreadableIssueFileException $failure) {
                $this->logger->warning('Failed to read a publication', ['path' => $file->absolutePath, 'exception' => $failure]);
                $failures[] = ['path' => $file->absolutePath, 'error' => $failure->getMessage()];
                continue;
            }
            if ($outcome === IssueFileOutcome::Held) {
                return new LibraryFilesImport($imported, $failures, held: true);
            }
            if ($outcome === IssueFileOutcome::Filed) {
                $imported[] = $file->absolutePath;
            }
        }
        if ($imported !== []) {
            $this->startRecognition();
            $this->languages->start();
        }

        return new LibraryFilesImport($imported, $failures);
    }

    private function startRecognition(): void
    {
        try {
            $this->bus->dispatch(new RecognizePagesMessage(automatic: true));
        } catch (Throwable $failure) {
            $this->logger->warning('Could not start recognizing the words of scanned pages; the hourly job does.', ['exception' => $failure]);
        }
    }

    private function prepare(Uuid $libraryId, DiscoveredFile $file): PreparedIssueFile
    {
        $copies = $this->publications->findCopiesByHashes($libraryId, [$file->hash]);
        $leftPaths = $this->leftPaths($libraryId, $file, $copies);
        $prepared = new PreparedIssueFile($file, $leftPaths);
        // A file that could not be read is read again: its server may have learned to since.
        $isKnown = array_any(
            $copies,
            static fn (IssueCopy $copy): bool => $copy->getContents()->isComplete()
                && in_array($copy->getPath(), [$file->absolutePath, ...$leftPaths], true),
        );
        $isCurrent = ($this->mediaFiles->findAvailableHashesByPaths($libraryId, [$file->absolutePath])[$file->absolutePath] ?? null) === $file->hash;

        return $isKnown || !$isCurrent ? $prepared : $this->read($libraryId, $prepared);
    }

    /** @throws UnreadableIssueFileException */
    private function read(Uuid $libraryId, PreparedIssueFile $prepared): PreparedIssueFile
    {
        try {
            $path = $this->mediaFiles->realPath($libraryId, $prepared->file->absolutePath)
                ?? throw new RuntimeException('The file left the folder of its library.');
            $read = $this->reader->read($path);
            $cover = $read->coverJpeg === null ? null : $this->covers->prepare($libraryId, $read->coverJpeg);
        } catch (Throwable $failure) {
            throw new UnreadableIssueFileException($failure->getMessage(), previous: $failure);
        }

        return new PreparedIssueFile($prepared->file, $prepared->leftPaths, $read, $cover);
    }

    private function write(Uuid $libraryId, PreparedIssueFile $entry): IssueFileOutcome
    {
        try {
            $filed = $this->transaction->run(function () use ($libraryId, $entry): FiledIssueFile {
                if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                    return new FiledIssueFile(IssueFileOutcome::Held);
                }
                $this->publications->lockLibrary($libraryId);
                $path = $entry->file->absolutePath;
                $hash = $this->mediaFiles->lockAvailableHashesByPathsForImport($libraryId, [$path])[$path] ?? null;

                return $hash === $entry->file->hash
                    ? $this->filing->file($libraryId, $entry)
                    : new FiledIssueFile(IssueFileOutcome::Outdated);
            });
        } catch (Throwable $failure) {
            if ($entry->cover !== null) {
                $this->covers->discard($entry->cover);
            }

            throw $failure;
        }
        if ($entry->cover !== null && !$filed->keepsCover) {
            $this->covers->discard($entry->cover);
        }
        foreach ($filed->formerCovers as $cover) {
            $this->covers->remove($cover);
        }

        return $filed->outcome;
    }

    /**
     * The paths of copies with the file's contents that no longer hold them: nothing is there any
     * more, another file is, or the file answers to both names. While a folder may only be
     * disconnected, its files stay where they are and this one is another copy.
     *
     * @param list<IssueCopy> $copies
     *
     * @return list<string>
     */
    private function leftPaths(Uuid $libraryId, DiscoveredFile $file, array $copies): array
    {
        $paths = array_map(static fn (IssueCopy $copy): string => $copy->getPath(), $copies)
            |> (static fn (array $paths): array => array_diff($paths, [$file->absolutePath]))
            |> array_values(...);
        if ($paths === []) {
            return [];
        }
        $missing = $this->mediaFiles->markMissingUnavailable($libraryId, $paths);
        $hashes = $this->mediaFiles->findAvailableHashesByPaths($libraryId, $paths);

        return array_filter($paths, fn (string $path): bool => array_key_exists($path, $missing)
            ? $missing[$path] === null
            : ($hashes[$path] ?? $file->hash) !== $file->hash || $this->mediaFiles->answersToOldName($libraryId, $path, $file->absolutePath))
            |> array_values(...);
    }
}
