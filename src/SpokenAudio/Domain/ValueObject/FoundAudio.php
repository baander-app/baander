<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** An audio file at its place in the library, as an import found it. */
final readonly class FoundAudio
{
    /** @param ?string $audioHash digest of its audio without the tags; null when that is not known */
    public function __construct(
        public string $path,
        public string $hash,
        public ?string $audioHash = null,
    ) {}
}
