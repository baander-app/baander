<?php

declare(strict_types=1);

namespace Baander\HttpClient;

final readonly class DownloadedFile
{
    /**
     * @param int     $bytes the size of the file now
     * @param ?int    $total the size that the host states for all of it
     * @param ?string $moved the address that took the place of the asked one for good; it can hold a secret
     * @param int     $resumedAt how many of the bytes were there before; 0 when the host sent the file from its beginning
     * @param list<string> $passed the addresses of the redirects on the way, which can hold a secret too
     */
    public function __construct(
        public DownloadEnd $end,
        public FileVersion $version,
        public int $bytes,
        public ?int $total = null,
        public ?string $type = null,
        #[\SensitiveParameter]
        public ?string $moved = null,
        public int $resumedAt = 0,
        #[\SensitiveParameter]
        public array $passed = [],
    ) {
    }
}
