<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/**
 * Disables every enabled guest account whose expiry has passed.
 *
 * A migration schedules it every minute; `app:user:guest:expire` dispatches the same command
 * on demand.
 */
final readonly class DisableExpiredGuestAccountsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Disable guest accounts whose expiry has passed, ending their sessions.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}
