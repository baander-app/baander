<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PreparedBookFile
{
    /** @param string $path the absolute path of a complete file, which can leave the cache at any time */
    public function __construct(public string $path, public string $mediaType)
    {
    }
}
