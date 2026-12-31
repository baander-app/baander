<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\ValueObject\BookField;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A book as administrators see it. */
#[Exclude]
final readonly class AdministeredBook
{
    /**
     * @param list<BookFileDetail> $files     the one that members read first
     * @param list<BookField>      $corrected the fields that no scan changes any more
     */
    public function __construct(
        public BookSummary $summary,
        public array $files,
        public array $corrected,
    ) {
    }
}
