<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Exception\LastSuperAdminException;
use App\Auth\Application\Exception\LiveConnectionsNotClosedException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\QueryTimeFault;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\AccountDepartureFollowUpInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\ServerControlException;
use App\Shared\Application\Port\ServerNotRunningException;
use App\Shared\Application\Service\DeletionTransaction;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Disables an account, takes it out of what other contexts hold it in, and ends every session it
 * has.
 *
 * One transaction takes, in order, the super admin continuity lock and the user row's lock, and
 * reads the user as of the lock. Under it the disable is saved on that copy, so a change another
 * transaction committed while the lock waited stays. Then each account departure participant
 * takes the user out with the reason "access ended" and takes its own locks, such as the user's
 * party; then CredentialChangeRevoker advances the credential epoch and revokes every access and
 * refresh token. A failure in any step leaves the account enabled and in its party. The advanced
 * epoch also refuses what was verified before the disable and issues later: a sign-in waiting on
 * the row, an unredeemed authorization code, an approved device code. Enabling the account later
 * restores none of it; the user signs in again.
 *
 * After the commit each account departure follow-up ends what its participant could not end
 * inside the transaction, such as the user's party encodes; a follow-up's failure is logged and
 * the disable stands. Then the web server closes the user's open WebSocket connections; closing
 * them earlier would let a reconnect pass on a token the commit has not yet revoked. Disabling a
 * disabled account leaves it unchanged, runs the follow-ups and closes any connection still open,
 * which is how an operator retries a close that failed. The install's only enabled super admin is
 * not disabled.
 *
 * The guest expiry disables through here with a guard, checked on the user as read under the
 * lock: a guest extended since the expiry query found it stays enabled, and nothing is followed up
 * or closed.
 */
final readonly class DisableUserHandler
{
    /**
     * @param iterable<AccountDepartureParticipantInterface> $departureParticipants
     * @param iterable<AccountDepartureFollowUpInterface>    $departureFollowUps
     */
    public function __construct(
        private UserLookup $userLookup,
        private UserRepositoryInterface $userRepository,
        private CredentialChangeRevoker $credentialChangeRevoker,
        private DeletionTransaction $deletions,
        private SuperAdminContinuity $superAdminContinuity,
        private LiveConnectionsPortInterface $liveConnections,
        private LoggerInterface $logger,
        #[AutowireIterator(AccountDepartureParticipantInterface::class)]
        private iterable $departureParticipants,
        #[AutowireIterator(AccountDepartureFollowUpInterface::class)]
        private iterable $departureFollowUps,
    ) {
    }

    /**
     * @return User the disabled user, as the disable saved it; still enabled when the guard refused the disable
     *
     * @throws UserNotFoundException when no user has the email address or public ID
     * @throws LastSuperAdminException when the user is the only enabled super admin
     * @throws LiveConnectionsNotClosedException when the disable committed but the web server did not close the connections
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another writer was in the way all the time
     */
    #[AsMessageHandler]
    public function __invoke(DisableUserCommand $command): User
    {
        $user = $this->userLookup->byIdentifier($command->getIdentifier());
        if (!$user->isDisabled()) {
            $disabled = $this->deletions->ofAccount(fn (): ?User => $this->disable($user, $command));
            if ($disabled === null) {
                return $user;
            }
            $user = $disabled;
        }

        $this->followUpDeparture($user, $command->getIdentifier());
        $this->closeLiveConnections($user, $command->getIdentifier());

        return $user;
    }

    /**
     * @return User|null the user as read under the row lock and disabled; null when the guard refused the disable
     *
     * @throws UserNotFoundException when the user was deleted while the lock waited
     */
    private function disable(User $lookedUp, DisableUserCommand $command): ?User
    {
        $this->superAdminContinuity->assertAnotherRemains($lookedUp);
        $user = $this->userRepository->lockAndFind($lookedUp->getId());
        $onlyIfGuestExpiredAt = $command->getOnlyIfGuestExpiredAt();
        if ($onlyIfGuestExpiredAt !== null && ($user === null || $user->isDisabled() || !$user->isGuestExpiredAt($onlyIfGuestExpiredAt))) {
            return null;
        }
        $user ??= throw UserNotFoundException::forIdentifier($command->getIdentifier());

        // The revoked token IDs are not needed: the connections close by user after the commit.
        $revoked = $this->credentialChangeRevoker->revokeSessions($user, null, function () use ($user): void {
            $user->disable();
            $this->userRepository->save($user);
            foreach ($this->departureParticipants as $participant) {
                $participant->depart($user->getId(), AccountDepartureReason::AccessEnded);
            }
        });

        return $user;
    }

    private function followUpDeparture(User $user, string $identifier): void
    {
        foreach ($this->departureFollowUps as $followUp) {
            try {
                $followUp->departed($user->getId());
            } catch (\Throwable $failure) {
                $this->logger->warning(
                    'An account departure follow-up failed after user "{user}" was disabled; the disable stands.',
                    ['user' => $identifier, 'exception' => $failure],
                );
            }
        }
    }

    private function closeLiveConnections(User $user, string $identifier): void
    {
        try {
            $this->liveConnections->closeForUser($user->getId());
        } catch (ServerNotRunningException) {
            // Only reached outside the web server: a console command in a container
            // without one, so the server's connections are not reachable from here.
            $this->logger->warning(
                'No web server runs in this container, so the open WebSocket connections of user "{user}" were not closed. '
                . 'Run app:user:disable in the web container to close them.',
                ['user' => $identifier],
            );
        } catch (ServerControlException $exception) {
            throw LiveConnectionsNotClosedException::forDisabledUser($identifier, $exception);
        }
    }
}
