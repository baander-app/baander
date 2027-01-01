<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Whether an email to an account arrives anywhere, for other contexts that offer to send one. */
interface EmailReachInterface
{
    /** False for an account without an address, or with one that nobody has confirmed. */
    public function isReachable(Uuid $user): bool;
}
