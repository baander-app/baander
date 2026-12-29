<?php

declare(strict_types=1);

namespace App\Download\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Whether an account may save media to its devices at all, whatever the media is. */
interface DownloadPermissionInterface
{
    /** False for a disabled and for a guest account, and while the setting `download.allowed` is off. */
    public function allows(Uuid $member): bool;
}
