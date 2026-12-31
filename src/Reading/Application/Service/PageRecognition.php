<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Reading\Domain\ValueObject\RecognizedText;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use Closure;
use Throwable;

/**
 * Reads the words of a page that has no text and stores them. The page is read by the path of its file, which
 * can hold another file by then, so the words are stored only when the file is the one that the last scan saw
 * before and after, and when the index still names its contents for that path.
 */
final readonly class PageRecognition
{
    /** A page that runs out of time or memory may do so because the server is busy. */
    private const int ATTEMPTS = 3;

    public function __construct(
        private PageRecognitionStoreInterface $store,
        private PublicationRepositoryInterface $publications,
        private LibraryMediaFilesInterface $files,
        private PdfDocumentPortInterface $documents,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return DocumentOutcome|null how the reading ended. The page waits on after all but `Done`, `Damaged` and
     *                         `Encrypted`. Null when the file is not the one that the last scan saw, or is away
     *                         with its folder; it waits a day
     *
     * @throws Throwable after a failure that is not in the page; its file waits a day
     */
    public function recognize(PageToRecognize $page): ?DocumentOutcome
    {
        try {
            $path = $this->unchangedPath($page);
            $read = $path === null ? null : $this->documents->recognize($path, $page->page);
            $isRead = $read !== null && $this->unchangedPath($page) !== null;
        } catch (Throwable $failure) {
            $this->change($page, fn () => $this->store->putOff($page));

            throw $failure;
        }
        if (!$isRead) {
            $this->change($page, fn () => $this->store->putOff($page));

            return null;
        }
        match ($read->outcome) {
            DocumentOutcome::Done, DocumentOutcome::Damaged, DocumentOutcome::Encrypted => $this->change(
                $page,
                fn () => $this->store->keep($page, RecognizedText::of($page->page, $read->words), $read->words),
            ),
            DocumentOutcome::LimitReached => $this->change($page, fn () => $this->store->putOffPage($page, self::ATTEMPTS)),
            // The server cannot read any page.
            DocumentOutcome::ConfinementUnavailable => null,
        };

        return $read->outcome;
    }

    /** @param Closure(): void $change */
    private function change(PageToRecognize $page, Closure $change): void
    {
        $this->transaction->run(function () use ($page, $change): void {
            $this->publications->lockLibrary($page->libraryId);
            $hash = $this->files->lockAvailableHashesByPathsForImport($page->libraryId, [$page->path])[$page->path] ?? null;
            if ($hash === $page->hash && $this->store->hold($page)) {
                $change();
            }
        });
    }

    /** @return string|null null when the file is away or has changed since the last scan */
    private function unchangedPath(PageToRecognize $page): ?string
    {
        clearstatcache();
        $path = $this->files->realPath($page->libraryId, $page->path);
        $file = $path === null ? false : @stat($path);

        return $file !== false && $file['size'] === $page->size && $file['mtime'] === $page->modifiedAt ? $path : null;
    }
}
