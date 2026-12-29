<?php

declare(strict_types=1);

namespace App\Media\Application\DTO;

use App\Shared\Domain\ValueObject\MediaContainer;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A file of a book or an episode that a member may listen to, where it lies now. */
#[Exclude]
final readonly class SpokenSource
{
    /** @param string $path the real path inside the library */
    public function __construct(
        public SpokenFile $file,
        public string $path,
        public ?MediaContainer $container,
    ) {}

    public function mediaType(): string
    {
        return $this->container?->mediaType() ?? 'application/octet-stream';
    }
}
