<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\DocumentSource;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What one job makes of one file: pictures of consecutive pages at one width, the words of such pages, or a prepared book. */
#[Exclude]
final readonly class PagePictureBatch
{
    private const int PAGES = 8;

    /** Small pictures cost less than the start of a job, and an overview needs many of them. */
    private const int OVERVIEW_PAGES = 24;

    /** The words of 50 pages of a magazine take 0.2 seconds, or 0.4 where there are many. */
    private const int WORD_PAGES = 50;

    /** Stands in a key where the width of pictures would. */
    private const string WORDS = 'words';

    private const string BOOK = 'book';

    /** The shape of key(); the media job script admits a page job only under a key that matches it. */
    public const string KEY_PATTERN = '/\A[a-f0-9]{16}-(?:240|1600|2400|words|book)-[1-9][0-9]{0,8}\z/D';

    /**
     * @param int|null $width         null for the words of the pages and for a book
     * @param int|null $requestedPage the page a reader waits for, done first; null while nobody waits
     * @param bool     $isBook        whether a book is prepared, which has no pages and counts as one
     */
    public function __construct(
        public DocumentSource $source,
        public ?int $width,
        public int $firstPage,
        public int $lastPage,
        public ?int $requestedPage,
        public bool $isBook = false,
    ) {
        if (!str_starts_with($source->path, '/')
            || ($isBook && [$width, $firstPage, $lastPage] !== [null, 1, 1])
            || ($width !== null && !in_array($width, PagePicturesInterface::WIDTHS, true))
            || $firstPage % self::pagesAt($width) !== 1
            || $lastPage < $firstPage || $lastPage >= $firstPage + self::pagesAt($width)
            || ($requestedPage !== null && ($requestedPage < $firstPage || $requestedPage > $lastPage))
            || preg_match(self::KEY_PATTERN, $this->key()) !== 1
        ) {
            throw new InvalidArgumentException('A batch of page pictures requires a file, a width that is offered or none, and the pages of one batch.');
        }
    }

    /** The batch that holds a page which a reader waits for. */
    public static function around(DocumentSource $source, int $pageCount, int $page, ?int $width): self
    {
        $first = $page - ($page - 1) % self::pagesAt($width);

        return new self($source, $width, $first, min($first + self::pagesAt($width) - 1, $pageCount), $page);
    }

    /** The preparation of a book that a reader opens. */
    public static function ofBook(DocumentSource $source): self
    {
        return new self($source, null, 1, 1, 1, isBook: true);
    }

    /** Whether a key() is that of a book. */
    public static function isKeyOfBook(string $key): bool
    {
        return str_contains($key, '-' . self::BOOK . '-');
    }

    /** The batch after this one, for which nobody waits yet; null at the end of the file. */
    public function following(int $pageCount): ?self
    {
        $first = $this->lastPage + 1;

        return $first > $pageCount
            ? null
            : new self($this->source, $this->width, $first, min($first + self::pagesAt($this->width) - 1, $pageCount), null);
    }

    public function key(): string
    {
        return $this->source->key . '-' . $this->kind() . '-' . $this->firstPage;
    }

    /** The width of the pictures, `words` or `book`; it names the folder of pictures and words too. */
    public function kind(): string
    {
        return $this->isBook ? self::BOOK : (string) ($this->width ?? self::WORDS);
    }

    private static function pagesAt(?int $width): int
    {
        return match ($width) {
            null => self::WORD_PAGES,
            PagePicturesInterface::OVERVIEW_WIDTH => self::OVERVIEW_PAGES,
            default => self::PAGES,
        };
    }
}
