<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface BookDownloadPermissionInterface
{
    /** Whether the member may save the original file of a book that they can read. */
    public function allows(Uuid $member): bool;
}
