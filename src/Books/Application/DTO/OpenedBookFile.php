<?php

declare(strict_types=1);

namespace App\Books\Application\DTO;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A prepared file for somebody who may have it. */
#[Exclude]
final readonly class OpenedBookFile
{
    /**
     * @param string            $path      of a complete file, which can leave the cache at any time
     * @param DateTimeImmutable $expiresAt until when a client may keep it
     */
    public function __construct(
        public string $path,
        public string $mediaType,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
