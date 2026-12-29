<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

final readonly class IssueCopyDetail
{
    /**
     * @param string   $path      below the folder of the library
     * @param int|null $pageCount null unless the file is readable
     */
    public function __construct(
        public string $publicId,
        public string $path,
        public int $size,
        public bool $available,
        public bool $hasText,
        public ?int $pageCount,
    ) {
    }
}
