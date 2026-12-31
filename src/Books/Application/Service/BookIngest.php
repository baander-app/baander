<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Books\Application\DTO\BookFileEntry;
use App\Books\Application\DTO\BookFileOutcome;
use App\Books\Application\DTO\FiledBookFile;
use App\Books\Application\Exception\UnreadableBookFileException;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Books\Domain\Service\BookText;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryFilesImport;
use App\Library\Application\Port\LibraryFilesIngestInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Imports the EPUB files of a library of books, each in a transaction of its own. A file is read before its
 * transaction, because the programs take seconds; the transaction then decides which book it is, since another
 * import can have changed the books in between.
 */
final readonly class BookIngest implements LibraryFilesIngestInterface
{
    public function __construct(
        private BookRepositoryInterface $books,
        private BookFileReader $reader,
        private BookCoverStore $covers,
        private BookFiling $filing,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {
    }

    #[\Override]
    public function imports(string $libraryType): bool
    {
        return $libraryType === LibraryType::Book->value;
    }

    #[\Override]
    public function titled(Uuid $libraryId, array $files): array
    {
        $byPath = array_column($files, null, 'absolutePath');
        $paths = $this->books->findFilesByPaths($libraryId, array_keys($byPath));
        $sameContents = $this->books->findFilesByHashes($libraryId, array_column($files, 'hash'));
        $hashes = array_map(static fn (BookFile $file): string => $file->getHash(), $sameContents);

        return array_filter(
            $byPath,
            static fn (DiscoveredFile $file): bool => isset($paths[$file->absolutePath]) || in_array($file->hash, $hashes, true),
        );
    }

    #[\Override]
    public function import(Uuid $libraryId, string $libraryType, array $files): LibraryFilesImport
    {
        $imported = [];
        $failures = [];
        foreach ($files as $file) {
            try {
                $entry = $this->prepare($libraryId, $file);
                $outcome = $this->write($libraryId, $entry);
                if ($outcome === BookFileOutcome::Unread) {
                    // Another import took the file whose contents this one was to keep.
                    $outcome = $this->write($libraryId, $this->read($libraryId, $file, $entry->leftPaths));
                }
            } catch (UnreadableBookFileException $failure) {
                $this->logger->warning('Failed to read a book', ['path' => $file->absolutePath, 'exception' => $failure]);
                $failures[] = ['path' => $file->absolutePath, 'error' => $failure->getMessage()];
                continue;
            }
            if ($outcome === BookFileOutcome::Held) {
                return new LibraryFilesImport($imported, $failures, held: true);
            }
            if ($outcome === BookFileOutcome::Filed) {
                $imported[] = $file->absolutePath;
            }
        }

        return new LibraryFilesImport($imported, $failures);
    }

    private function prepare(Uuid $libraryId, DiscoveredFile $file): BookFileEntry
    {
        $same = $this->books->findFilesByHashes($libraryId, [$file->hash]);
        $atPath = $this->books->findFilesByPaths($libraryId, [$file->absolutePath])[$file->absolutePath] ?? null;
        if ($atPath !== null && $atPath->getHash() !== $file->hash) {
            // Other files with the former text can have been deleted since they were scanned, and decide whose book this is.
            $files = $this->books->findFilesOfBook($atPath->getBookId());
            $this->mediaFiles->markMissingUnavailable($libraryId, array_map(static fn (BookFile $other): string => $other->getPath(), $files));
        }
        $leftPaths = $this->leftPaths($libraryId, $file, $same);
        // A file that could not be read is read again, because its server may have learned to since, and so is one
        // that was read by older rules.
        $isKnown = array_any(
            $same,
            static fn (BookFile $known): bool => $known->getContents()->isComplete(PreparedBooksInterface::VERSION)
                && in_array($known->getPath(), [$file->absolutePath, ...$leftPaths], true),
        );
        $isCurrent = ($this->mediaFiles->findAvailableHashesByPaths($libraryId, [$file->absolutePath])[$file->absolutePath] ?? null) === $file->hash;

        return $isKnown || !$isCurrent ? new BookFileEntry($file, $leftPaths) : $this->read($libraryId, $file, $leftPaths);
    }

    /**
     * @param list<string> $leftPaths
     *
     * @throws UnreadableBookFileException
     */
    private function read(Uuid $libraryId, DiscoveredFile $file, array $leftPaths): BookFileEntry
    {
        try {
            $path = $this->mediaFiles->realPath($libraryId, $file->absolutePath)
                ?? throw new RuntimeException('The file left the folder of its library.');
            $read = $this->reader->read($path);
            $cover = $read->coverJpeg === null ? null : $this->covers->prepare($libraryId, $read->coverJpeg);
        } catch (Throwable $failure) {
            throw new UnreadableBookFileException($failure->getMessage(), previous: $failure);
        }
        $digest = BookText::digest($read->sections);
        $sameText = $digest === null ? [] : $this->books->findFilesByText($libraryId, $digest);

        return new BookFileEntry($file, [...$leftPaths, ...$this->leftPaths($libraryId, $file, $sameText)], $read, $cover);
    }

    private function write(Uuid $libraryId, BookFileEntry $entry): BookFileOutcome
    {
        try {
            $filed = $this->transaction->run(function () use ($libraryId, $entry): FiledBookFile {
                if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                    return new FiledBookFile(BookFileOutcome::Held);
                }
                $this->books->lockLibrary($libraryId);
                $path = $entry->file->absolutePath;
                $hash = $this->mediaFiles->lockAvailableHashesByPathsForImport($libraryId, [$path])[$path] ?? null;

                return $hash === $entry->file->hash
                    ? $this->filing->file($libraryId, $entry)
                    : new FiledBookFile(BookFileOutcome::Outdated);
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
     * The paths of known files that no longer hold what they did: nothing is there any more, another file is, or
     * the found file answers to both names. While a folder may only be disconnected, its files stay where they
     * are and the found one is another copy.
     *
     * @param list<BookFile> $known
     *
     * @return list<string>
     */
    private function leftPaths(Uuid $libraryId, DiscoveredFile $file, array $known): array
    {
        $formerHashes = [];
        foreach ($known as $stored) {
            if ($stored->getPath() !== $file->absolutePath) {
                $formerHashes[$stored->getPath()] = $stored->getHash();
            }
        }
        if ($formerHashes === []) {
            return [];
        }
        $paths = array_keys($formerHashes);
        $missing = $this->mediaFiles->markMissingUnavailable($libraryId, $paths);
        $hashes = $this->mediaFiles->findAvailableHashesByPaths($libraryId, $paths);

        return array_filter($paths, fn (string $path): bool => array_key_exists($path, $missing)
            ? $missing[$path] === null
            : ($hashes[$path] ?? $formerHashes[$path]) !== $formerHashes[$path] || $this->mediaFiles->answersToOldName($libraryId, $path, $file->absolutePath))
            |> array_values(...);
    }
}
