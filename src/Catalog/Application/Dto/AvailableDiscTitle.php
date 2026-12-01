<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Catalog\Domain\ReadModel\BoundDiscTitle;
use App\Library\Application\Message\DiscBackupObserved;

/**
 * A bound disc title that can play now: its backup is present with a confirmed title table that
 * still lists the title, and the Video's probe was taken from that table's revision.
 *
 * @phpstan-import-type DiscTitleMetadata from DiscBackupObserved
 */
final readonly class AvailableDiscTitle
{
    /** @param DiscTitleMetadata $title the title's entry in the confirmed title table */
    public function __construct(
        public BoundDiscTitle $bound,
        public DiscBackupObserved $backup,
        public array $title,
    ) {
    }
}
