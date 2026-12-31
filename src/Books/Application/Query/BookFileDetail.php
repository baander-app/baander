<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\ValueObject\BookCondition;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class BookFileDetail
{
    /**
     * @param string $path           below the folder of the library
     * @param int    $characterCount 0 unless the file is readable
     * @param bool   $isAvailable    whether the last scan found the file
     */
    public function __construct(
        public string $publicId,
        public string $path,
        public int $size,
        public BookCondition $condition,
        public int $characterCount,
        public bool $isAvailable,
    ) {
    }
}
