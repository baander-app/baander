<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Library;

use App\Shared\Domain\Model\Uuid;

/** Asks title-race.php for an album merge, which production starts through its port and not with a message. */
final readonly class AlbumsToMerge
{
    public function __construct(public Uuid $target, public Uuid $source)
    {
    }
}
