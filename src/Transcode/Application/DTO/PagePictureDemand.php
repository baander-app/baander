<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Who waits for page pictures while a batch is drawn. */
#[Exclude]
final readonly class PagePictureDemand
{
    /**
     * @param list<int> $pages     those of the batch that requests wait for, the published ones included until their
     *                             requests have left
     * @param bool      $elsewhere whether a request waits for a batch that could be claimed instead
     */
    public function __construct(public array $pages, public bool $elsewhere)
    {
    }
}
