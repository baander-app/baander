<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DocumentCover
{
    /** @param string $jpeg the bytes of the picture, empty when the outcome is not `Done` */
    public function __construct(public DocumentOutcome $outcome, public string $jpeg = '')
    {
    }
}
