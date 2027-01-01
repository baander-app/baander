<?php

declare(strict_types=1);

namespace App\Notification\Application\Port;

use App\Notification\Application\DTO\PushServerKeys;

interface PushServerKeysInterface
{
    /** The operator's pair, otherwise the server's own, which the first call makes. */
    public function current(): PushServerKeys;
}
