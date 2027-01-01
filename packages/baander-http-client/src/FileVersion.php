<?php

declare(strict_types=1);

namespace Baander\HttpClient;

/** The file that an address answered with at one time, by what its host says of it. */
final readonly class FileVersion
{
    /** @param string $url the address that answered, behind all redirects; it can hold a secret */
    public function __construct(
        #[\SensitiveParameter]
        public string $url,
        public ?string $etag = null,
        public ?string $modified = null,
    ) {
    }

    /** What tells whether bytes that came at two times are of one file: a weak ETag does not. */
    public function exactly(): ?string
    {
        return $this->etag !== null && !str_starts_with($this->etag, 'W/') ? $this->etag : $this->modified;
    }
}
