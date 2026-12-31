<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface StoredPositionsInterface
{
    /** Null when the member has not opened the book. */
    public function of(PublicId $book, Uuid $member): ?StoredPosition;
}
