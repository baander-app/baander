<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PagePictureCacheUsage
{
    /** @param int $limitBytes what the pictures may take together */
    public function __construct(public int $pages, public int $bytes, public int $limitBytes)
    {
    }
}
