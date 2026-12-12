<?php

declare(strict_types=1);

namespace Baander\Images\Build;

final readonly class BuildOptions
{
    /** @param list<string> $additionalTags
     * @param list<string> $cacheFrom
     * @param list<string> $cacheTo
     * @param array<string,string> $labels
     * @param bool $provenance false omits the provenance attestation, whose record of the build
     *     gives every rebuild of unchanged inputs a new image ID
     */
    public function __construct(
        public bool $buildx = false,
        public array $additionalTags = [],
        public array $cacheFrom = [],
        public array $cacheTo = [],
        public ?string $builder = null,
        public array $labels = [],
        public bool $provenance = true,
    ) {
        if (!$buildx && ($cacheFrom !== [] || $cacheTo !== [])) {
            throw new \InvalidArgumentException('Build cache exporters require buildx.');
        }
        if (!$buildx && $builder !== null) {
            throw new \InvalidArgumentException('A named builder requires buildx.');
        }
    }
}
