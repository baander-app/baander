<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\AdministratorAction;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/** Deletes the records of administrator actions that are more than a year old. A migration schedules it daily. */
final readonly class PurgeAdministratorActionsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Delete the records of administrator actions that are more than a year old.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}
