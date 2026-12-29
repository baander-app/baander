<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface IssueDownloadPermissionInterface
{
    /** Whether the member may save the original file of an issue that they can read. */
    public function allows(Uuid $member): bool;
}
