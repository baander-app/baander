<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** An entry of the manifest whose file is in the archive. */
#[Exclude]
final readonly class PackageItem
{
    /** @param list<string> $properties */
    public function __construct(
        public string $id,
        public string $name,
        public string $mediaType,
        public array $properties,
        public ?string $fallback,
    ) {
    }

    /** @return 'document'|'drawing'|'picture'|null null for a kind that no browser shows as a page */
    public function kind(): ?string
    {
        $extension = strtolower(pathinfo($this->name, PATHINFO_EXTENSION));

        return match (true) {
            $this->mediaType === 'image/svg+xml' => 'drawing',
            in_array($this->mediaType, ['application/xhtml+xml', 'text/html', 'text/x-oeb1-document'], true) => 'document',
            in_array($this->mediaType, ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true) => 'picture',
            // A type that says nothing leaves the name.
            !in_array($this->mediaType, ['', 'application/octet-stream', 'application/xml', 'text/xml', 'text/plain'], true) => null,
            $extension === 'svg' => 'drawing',
            in_array($extension, ['xhtml', 'html', 'htm'], true) => 'document',
            in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], true) => 'picture',
            default => null,
        };
    }
}
