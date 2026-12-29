<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Pdf;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PdfCover
{
    /** @param string $jpeg the bytes of the picture, empty when the outcome is not `Done` */
    public function __construct(public PdfOutcome $outcome, public string $jpeg = '')
    {
    }
}
