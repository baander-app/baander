<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The size of a page as a reader sees it, cropped and turned, in points of 1/72 inch. */
#[Exclude]
final readonly class PageSize
{
    public function __construct(public float $width, public float $height)
    {
    }
}
