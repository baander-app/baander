<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A request of the web server that waits for a page of a batch; a book counts as its page 1. */
#[Exclude]
final readonly class PagePictureRequest
{
    /** @param string $token names this request alone among those that wait for the batch */
    public function __construct(public PagePictureBatch $batch, public int $page, public string $token)
    {
        if ($page < $batch->firstPage || $page > $batch->lastPage || $token === '') {
            throw new InvalidArgumentException('A request waits for a page of its batch under a name of its own.');
        }
    }
}
