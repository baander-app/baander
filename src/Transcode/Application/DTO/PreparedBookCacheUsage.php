<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PreparedBookCacheUsage
{
    /** @param int $limitBytes what all prepared books may take together */
    public function __construct(public int $books, public int $bytes, public int $limitBytes)
    {
    }
}
