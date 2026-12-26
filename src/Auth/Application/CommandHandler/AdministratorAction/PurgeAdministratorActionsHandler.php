<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\AdministratorAction;

use App\Auth\Application\Command\AdministratorAction\PurgeAdministratorActionsCommand;
use App\Auth\Application\Port\AdministratorActionLogInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class PurgeAdministratorActionsHandler
{
    public function __construct(
        private AdministratorActionLogInterface $log,
    ) {
    }

    /** @return string the run's outcome, which the scheduler records */
    #[AsMessageHandler]
    public function __invoke(PurgeAdministratorActionsCommand $command): string
    {
        $deleted = $this->log->purgeExpired();

        return sprintf('Deleted %d %s of administrator actions that %s more than a year old.', $deleted, $deleted === 1 ? 'record' : 'records', $deleted === 1 ? 'was' : 'were');
    }
}
