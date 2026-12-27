<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The file a transfer request serves, and what its response says about it. */
#[Exclude]
final readonly class TransferFile
{
    /**
     * @param string $path the file's path; for the library's own file, the real path the library resolved
     * @param bool $original whether it is the library's own file rather than one the server prepared
     * @param string $sha256 the file's SHA-256 in lowercase hex
     * @param string $fileName the UTF-8 name the file is saved under
     * @param string $asciiFileName its ASCII fallback
     */
    public function __construct(
        public string $path,
        public bool $original,
        public string $contentType,
        public string $sha256,
        public DateTimeImmutable $readyAt,
        public string $fileName,
        public string $asciiFileName,
    ) {
    }
}
