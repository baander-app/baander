<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Exception\LastSuperAdminException;
use App\Auth\Application\Exception\LiveConnectionsNotClosedException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\ServerControlException;
use App\Shared\Application\Port\ServerNotRunningException;
use App\Shared\Application\Port\TransactionPortInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes a user account, for the admin panel and `app:user:delete`, and ends its open
 * WebSocket connections.
 *
 * One transaction takes, in order, the super admin continuity lock, the user row's lock and
 * whatever each account departure participant locks, then deletes the row. The participants take
 * the user out before the row goes, so a party passes its host role on as after a leave instead
 * of losing a member to a foreign key's cascade; a participant that fails rolls the deletion back.
 * The deletion takes the user's tokens with it, and its cascade the user's transcode sessions,
 * jobs and their runtime state, so it runs no account departure follow-up. The cascade into the
 * verification and reset tokens needs no lock of its own: every writer of those rows locks the
 * user's row first, so it waits for the deletion there and holds none of them. After the commit the
 * web server closes the user's open connections; closing them earlier would let a reconnect pass
 * on a token the commit has not yet removed. The install's only enabled super admin is not
 * deleted.
 *
 * The DELETE cascades into tables that no participant locks, so it can deadlock with a write of the
 * member's own that holds one of their rows and then checks its foreign key to the user. The
 * participants only write rows, which the rollback takes back, so the transaction runs again.
 */
final readonly class DeleteUserHandler
{
    private const int ATTEMPTS = 3;

    /** @param iterable<AccountDepartureParticipantInterface> $departureParticipants */
    public function __construct(
        private UserLookup $userLookup,
        private UserRepositoryInterface $userRepository,
        private TransactionPortInterface $transaction,
        private SuperAdminContinuity $superAdminContinuity,
        private LiveConnectionsPortInterface $liveConnections,
        private LoggerInterface $logger,
        #[AutowireIterator(AccountDepartureParticipantInterface::class)]
        private iterable $departureParticipants,
    ) {
    }

    /**
     * @throws UserNotFoundException when no user has the email address or public ID
     * @throws LastSuperAdminException when the user is the only enabled super admin
     * @throws LiveConnectionsNotClosedException when the deletion committed but the web server did not close the connections
     * @throws TransactionDeadlockException when every attempt deadlocked with another writer
     */
    #[AsMessageHandler]
    public function __invoke(DeleteUserCommand $command): void
    {
        $user = $this->userLookup->byIdentifier($command->identifier);

        $this->delete($user);
        $this->closeLiveConnections($user, $command->identifier);
    }

    private function delete(User $user): void
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->transaction->run(fn () => $this->deleteWithinTransaction($user));

                return;
            } catch (TransactionDeadlockException $deadlock) {
                if ($attempt === self::ATTEMPTS) {
                    throw $deadlock;
                }
            }
        }
    }

    private function deleteWithinTransaction(User $user): void
    {
        $this->superAdminContinuity->assertAnotherRemains($user);
        // The user's row is locked before the participants lock theirs, the order every account
        // departure keeps; left to the DELETE, it would be locked after the party's row.
        if ($this->userRepository->lockCredentialEpoch($user->getId()) === null) {
            // Another deletion committed while this one waited.
            return;
        }

        foreach ($this->departureParticipants as $participant) {
            $participant->depart($user->getId(), AccountDepartureReason::AccountDeleted);
        }
        $this->userRepository->delete($user->getId());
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
