<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Application\Port\Document\DocumentOutcome;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A batch of page pictures as its row stood when it was read. A batch that is drawn has no row. */
#[Exclude]
final readonly class PagePictureWork
{
    /**
     * @param int             $generation raised by every claim
     * @param DocumentOutcome|null $outcome    why the batch failed; null also when no program ran
     */
    public function __construct(
        public PagePictureBatch $batch,
        public int $generation,
        public bool $failed = false,
        public ?DocumentOutcome $outcome = null,
    ) {
    }
}
