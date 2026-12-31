<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A PDF, a comic or a book that a reader opens, as the last scan of its library found it. */
#[Exclude]
final readonly class DocumentSource
{
    /**
     * @param string $path       the real path of the file
     * @param string $key        16 hex digits that name what is kept of a file within its library
     * @param int    $size       in bytes; a file of another size or time is not read
     * @param int    $modifiedAt in epoch seconds, as filemtime() reports it
     */
    public function __construct(
        public string $path,
        public string $key,
        public int $size,
        public int $modifiedAt,
    ) {
    }
}
