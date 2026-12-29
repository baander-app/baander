<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Pdf;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PdfText
{
    /**
     * @param list<string> $pages one text per page, valid UTF-8 without NUL and empty for a page without a
     *                            text layer; no page when the outcome is not `Done`
     */
    public function __construct(public PdfOutcome $outcome, public array $pages = [])
    {
    }
}
