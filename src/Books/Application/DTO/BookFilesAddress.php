<?php

declare(strict_types=1);

namespace App\Books\Application\DTO;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Where a client gets the prepared files of a book. */
#[Exclude]
final readonly class BookFilesAddress
{
    /**
     * @param string $path       with a slash at its end, to which the name of a file is added
     * @param string $revision   as the book has it
     * @param string $capability opens the files without a token until it expires
     */
    public function __construct(
        public string $path,
        public DateTimeImmutable $expiresAt,
        public string $revision,
        public string $capability,
    ) {
    }
}
