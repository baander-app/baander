<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DocumentPages
{
    /** @param list<PageSize> $sizes one size per page, at least one when the outcome is `Done` and none otherwise */
    public function __construct(public DocumentOutcome $outcome, public array $sizes = [])
    {
    }
}
