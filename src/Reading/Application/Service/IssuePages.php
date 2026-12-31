<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Reading\Application\DTO\OriginalIssueFile;
use App\Reading\Application\Exception\IssueNotReadableException;
use App\Reading\Application\Exception\IssuePageNotDrawnException;
use App\Reading\Application\Exception\IssuePageNotReadyException;
use App\Reading\Application\Exception\PageWordsNotReadException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\IssuePageTextInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueFileType;
use App\Reading\Domain\ValueObject\PageWords;
use App\Reading\Domain\ValueObject\SearchedWords;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\Document\PagePictureSource;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\PageWordsInterface;
use App\Transcode\Application\Port\Document\DocumentOutcome;

/** What a reader opens of an issue: its pages, their text and words, and the original file. */
final readonly class IssuePages
{
    public function __construct(
        private IssueCopyResolverInterface $copies,
        private LibraryMediaFilesInterface $files,
        private PagePicturesInterface $pictures,
        private PageWordsInterface $words,
        private IssuePageTextInterface $texts,
    ) {
    }

    /**
     * Waits while the page is drawn.
     *
     * @return string the path of a JPEG, which can leave the cache at any time
     *
     * @throws InvalidInputException      when pages are not drawn at the width
     * @throws NotFoundException
     * @throws IssueNotReadableException
     * @throws IssuePageNotReadyException
     * @throws IssuePageNotDrawnException
     */
    public function picture(PublicId $issue, LibraryReadScope $scope, int $page, int $width): string
    {
        if (!in_array($width, PagePicturesInterface::WIDTHS, true)) {
            $widths = PagePicturesInterface::WIDTHS;
            $widest = array_pop($widths);
            throw new InvalidInputException(sprintf('Pages are drawn %s or %d pixels wide.', implode(', ', $widths), $widest));
        }
        $copy = $this->readable($issue, $scope, $page);
        try {
            return $this->pictures->page($this->source($copy, $issue), $copy->pageCount, $page, $width);
        } catch (PagePictureBusyException) {
            throw new IssuePageNotReadyException();
        } catch (PagePictureFailedException $failure) {
            throw $failure->outcome === DocumentOutcome::ConfinementUnavailable
                ? new IssueNotReadableException(CopyCondition::Unsupported)
                : new IssuePageNotDrawnException();
        }
    }

    /**
     * Waits while the words are read.
     *
     * @param string $query as for a search in the issue; what it finds is marked
     *
     * @throws NotFoundException
     * @throws IssueNotReadableException
     * @throws IssuePageNotReadyException
     * @throws PageWordsNotReadException
     */
    public function words(PublicId $issue, LibraryReadScope $scope, int $page, string $query): PageWords
    {
        $copy = $this->readable($issue, $scope, $page);
        try {
            // Neither a page without words needs a job nor one whose words were recognized. A comic has no words.
            $placed = $this->texts->of($copy->id, $page) === ''
                ? []
                : $this->texts->recognized($copy->id, $page) ?? $this->words->words($this->source($copy, $issue), $copy->pageCount, $page);
        } catch (PagePictureBusyException) {
            throw new IssuePageNotReadyException();
        } catch (PagePictureFailedException $failure) {
            throw $failure->outcome === DocumentOutcome::ConfinementUnavailable
                ? new IssueNotReadableException(CopyCondition::Unsupported)
                : new PageWordsNotReadException();
        }

        return PageWords::read($page, $placed, SearchedWords::in($query));
    }

    /**
     * Empty for a page without words.
     *
     * @throws NotFoundException
     * @throws IssueNotReadableException
     */
    public function text(PublicId $issue, LibraryReadScope $scope, int $page): string
    {
        return $this->texts->of($this->readable($issue, $scope, $page)->id, $page);
    }

    /**
     * The issue's file, also one whose pages the server cannot read.
     *
     * @throws NotFoundException
     */
    public function original(PublicId $issue, LibraryReadScope $scope): OriginalIssueFile
    {
        $copy = $this->copies->best($issue, $scope) ?? throw ReadingNotFoundException::issue($issue);

        return new OriginalIssueFile($this->path($copy, $issue), IssueFileType::of($copy->path));
    }

    private function readable(PublicId $issue, LibraryReadScope $scope, int $page): ResolvedIssueCopy
    {
        $copy = $this->copies->best($issue, $scope) ?? throw ReadingNotFoundException::issue($issue);
        if ($copy->condition !== CopyCondition::Readable) {
            throw new IssueNotReadableException($copy->condition);
        }
        if ($page < 1 || $page > $copy->pageCount) {
            throw new NotFoundException(sprintf('The issue has no page %d.', $page));
        }

        return $copy;
    }

    /**
     * The library is part of the name because the hash is a 64-bit xxh3: whoever writes to one library can
     * give a file the hash of a file in another, and no library may show pictures of another one's file.
     * The number at the end goes up when pages are drawn differently, so that no stored picture is shown.
     */
    private function source(ResolvedIssueCopy $copy, PublicId $issue): PagePictureSource
    {
        $key = substr(hash('sha256', $copy->libraryId->toString() . ':' . $copy->hash . ':2'), 0, 16);

        return new PagePictureSource($this->path($copy, $issue), $key, $copy->size, $copy->modifiedAt);
    }

    private function path(ResolvedIssueCopy $copy, PublicId $issue): string
    {
        return $this->files->realPath($copy->libraryId, $copy->path) ?? throw ReadingNotFoundException::issue($issue);
    }
}
