<?php

declare(strict_types=1);

namespace App\Session\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface DeviceOwnershipInterface
{
    public function ownsDevice(Uuid $userId, PublicId $deviceId): bool;
}
