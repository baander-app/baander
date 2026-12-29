<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class PagePictureClaim
{
    /** @param string $token names this claim alone; the row carries it while the claim holds */
    public function __construct(public PagePictureWork $work, public string $token)
    {
    }
}
