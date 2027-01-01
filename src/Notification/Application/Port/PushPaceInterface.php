<?php

declare(strict_types=1);

namespace App\Notification\Application\Port;

use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Shared\Domain\Model\Uuid;

/** Keeps one member from making another's devices ring without end, by inviting and taking back in a loop for example. */
interface PushPaceInterface
{
    /** Counts one more message for the member. False when it is one too many, which only a message that another member raises can be. */
    public function allows(Uuid $userId, NotificationCategory $category): bool;
}
