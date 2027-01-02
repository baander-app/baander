<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/**
 * Goes on with every deletion of an account that broke off.
 *
 * A migration schedules it every minute; `app:user:deletion:finish` dispatches the same command
 * on demand.
 */
final readonly class FinishAccountDeletionsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Go on with the deletion of accounts that broke off.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}
