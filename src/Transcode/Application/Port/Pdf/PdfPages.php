<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Pdf;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PdfPages
{
    /** @param list<PdfPageSize> $sizes one size per page, at least one when the outcome is `Done` and none otherwise */
    public function __construct(public PdfOutcome $outcome, public array $sizes = [])
    {
    }
}
