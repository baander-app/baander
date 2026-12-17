<?php

declare(strict_types=1);

namespace App\Shared\Application\LiveUpdates;

use App\Shared\Domain\Model\Uuid;

interface LiveSubscriptions
{
    /** @param bool $administration whether the connection may receive the administration families its principal holds */
    public function subscribe(int $fd, Uuid $principal, bool $administration): void;

    public function unsubscribe(int $fd): void;
}
