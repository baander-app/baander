<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Application\Port\Pdf\PagePicturesInterface;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Consecutive pages of one PDF at one width, which one job draws. */
#[Exclude]
final readonly class PagePictureBatch
{
    public const int PAGES = 8;

    /** The shape of key(); the media job script admits a page job only under a key that matches it. */
    public const string KEY_PATTERN = '/\A[a-f0-9]{16}-[1-9][0-9]{3}-[1-9][0-9]{0,8}\z/D';

    /**
     * @param string   $sourceHash    the xxh3 digest of the file
     * @param int|null $requestedPage the page a reader waits for, drawn first; null while nobody waits
     */
    public function __construct(
        public string $sourcePath,
        public string $sourceHash,
        public int $width,
        public int $firstPage,
        public int $lastPage,
        public ?int $requestedPage,
    ) {
        if (!str_starts_with($sourcePath, '/')
            || !in_array($width, PagePicturesInterface::WIDTHS, true)
            || $firstPage % self::PAGES !== 1
            || $lastPage < $firstPage || $lastPage >= $firstPage + self::PAGES
            || ($requestedPage !== null && ($requestedPage < $firstPage || $requestedPage > $lastPage))
            || preg_match(self::KEY_PATTERN, $this->key()) !== 1
        ) {
            throw new InvalidArgumentException('A batch of page pictures requires a file, a width that is offered and the pages of one batch.');
        }
    }

    /** The batch that holds a page which a reader waits for. */
    public static function around(string $sourcePath, string $sourceHash, int $pageCount, int $page, int $width): self
    {
        $first = $page - ($page - 1) % self::PAGES;

        return new self($sourcePath, $sourceHash, $width, $first, min($first + self::PAGES - 1, $pageCount), $page);
    }

    /** The batch after this one, for which nobody waits yet; null at the end of the file. */
    public function following(int $pageCount): ?self
    {
        $first = $this->lastPage + 1;

        return $first > $pageCount
            ? null
            : new self($this->sourcePath, $this->sourceHash, $this->width, $first, min($first + self::PAGES - 1, $pageCount), null);
    }

    public function key(): string
    {
        return $this->sourceHash . '-' . $this->width . '-' . $this->firstPage;
    }
}
