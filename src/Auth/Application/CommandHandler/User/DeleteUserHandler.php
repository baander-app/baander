<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Exception\LastSuperAdminException;
use App\Auth\Application\Exception\LiveConnectionsNotClosedException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\AccountDeletion;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\QueryTimeFault;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\ServerControlException;
use App\Shared\Application\Port\ServerNotRunningException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes a user account, for the admin panel and `app:user:delete`, and answers when it is gone.
 *
 * The first transaction ends the account, or refuses to. Right after its commit the web server closes the user's open
 * WebSocket connections; closing them earlier would let a reconnect pass on a token that the commit has not yet
 * revoked. Then the rows go in parts, and the account last ({@see AccountDeletion}). A deletion that breaks off after
 * the first transaction is finished by FinishAccountDeletionsHandler, or by deleting the account again. What cannot
 * be closed the first time is tried once more at the end, where it is reported.
 */
final readonly class DeleteUserHandler
{
    public function __construct(
        private UserLookup $userLookup,
        private AccountDeletion $deletion,
        private LiveConnectionsPortInterface $liveConnections,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws UserNotFoundException when no user has the email address or public ID
     * @throws LastSuperAdminException when the user is the only enabled super admin
     * @throws LiveConnectionsNotClosedException when the account is gone but the web server did not close the connections
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another writer was in the way all the time
     */
    #[AsMessageHandler]
    public function __invoke(DeleteUserCommand $command): void
    {
        $user = $this->userLookup->evenIfBeingDeleted($command->identifier);

        $this->deletion->begin($user);
        try {
            $this->liveConnections->closeForUser($user->getId());
        } catch (ServerControlException) {
        }
        $this->deletion->finish($user->getId());

        $this->closeLiveConnections($user, $command->identifier);
    }

    private function closeLiveConnections(User $user, string $identifier): void
    {
        try {
            $this->liveConnections->closeForUser($user->getId());
        } catch (ServerNotRunningException) {
            // Only reached outside the web server: a console command in a container
            // without one, so the server's connections are not reachable from here.
            $this->logger->warning(
                'No web server runs in this container, so the open WebSocket connections of the deleted user "{user}" were not closed. '
                . 'The web server closes them within a minute.',
                ['user' => $identifier],
            );
        } catch (ServerControlException $exception) {
            throw LiveConnectionsNotClosedException::forDeletedUser($identifier, $exception);
        }
    }
}
