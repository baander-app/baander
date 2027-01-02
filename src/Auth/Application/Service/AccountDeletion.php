<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\Exception\LastSuperAdminException;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\QueryTimeFault;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\AccountDeletionPartInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Domain\Model\Uuid;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Deletes an account in short transactions, each of which takes the lock of the deletions and lets go of it with its
 * commit, so that no other member waits for more than one of them.
 *
 * begin() is the only one that can refuse. It ends the account: nobody signs in with it any more, its tokens are void,
 * and it has left its party. It also marks the account, which finds the deletion again when it breaks off. finish()
 * deletes what the member alone sees, in parts, and at last the account with everything else in one transaction, as
 * the cascades of its row and the departure participants do it. It can run any number of times, and two that run
 * beside each other take turns.
 */
final readonly class AccountDeletion
{
    /** After so long without a sign of life a deletion has broken off. One part waits for others for a minute at most. */
    public const int IDLE_SECONDS = 120;

    private const int SIGN_OF_LIFE_SECONDS = 20;

    /**
     * @param iterable<AccountDepartureParticipantInterface> $participants
     * @param iterable<AccountDeletionPartInterface>         $parts
     */
    public function __construct(
        private UserRepositoryInterface $users,
        private CredentialChangeRevoker $credentials,
        private SuperAdminContinuity $superAdminContinuity,
        private DeletionTransaction $deletions,
        private DeletionInParts $inParts,
        private ClockInterface $clock,
        #[AutowireIterator(AccountDepartureParticipantInterface::class)]
        private iterable $participants,
        #[AutowireIterator(AccountDeletionPartInterface::class)]
        private iterable $parts,
        private DepartureFollowUps $followUps,
    ) {
    }

    /**
     * @throws LastSuperAdminException when the user is the only enabled super admin; nothing has changed then
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another writer was in the way all the time; nothing has changed then
     */
    public function begin(User $user): void
    {
        $this->deletions->ofAccount(function () use ($user): void {
            $this->superAdminContinuity->assertAnotherRemains($user);
            $current = $this->users->lockAndFind($user->getId());
            if ($current === null) {
                // Another deletion finished while this one waited.
                return;
            }
            if ($current->isBeingDeleted()) {
                $this->users->keepDeletion($user->getId());

                return;
            }
            // The caller closes the connections by user.
            $revoked = $this->credentials->revokeSessions($current, null, function () use ($user): void {
                $this->users->beginDeletion($user->getId());
                $this->depart($user->getId(), AccountDepartureReason::DeletionBegan);
            });
        });
        $this->followUps->run($user);
    }

    /** @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when another writer was in the way all the time; the rest is left for the next time */
    public function finish(Uuid $user): void
    {
        $alive = $this->clock->now();
        foreach ($this->parts as $part) {
            $this->inParts->run(function (int $most) use ($user, $part, &$alive): bool {
                if ($alive < $this->clock->now()->modify('-' . self::SIGN_OF_LIFE_SECONDS . ' seconds')) {
                    $this->deletions->ofAccount(fn () => $this->users->keepDeletion($user));
                    $alive = $this->clock->now();
                }

                return $this->deletions->ofAccount(static function () use ($user, $part, $most): bool {
                    $delete = $part->lockSome($user, $most);
                    $delete?->__invoke();

                    return $delete !== null;
                });
            });
        }
        $this->deletions->ofAccount(function () use ($user): void {
            // The user's row is locked before the participants lock theirs, the order every account
            // departure keeps; left to the DELETE, it would be locked after the party's row.
            if ($this->users->lockCredentialEpoch($user) !== null) {
                $this->depart($user, AccountDepartureReason::AccountDeleted);
                $this->users->delete($user);
            }
        });
    }

    private function depart(Uuid $user, AccountDepartureReason $reason): void
    {
        foreach ($this->participants as $participant) {
            $participant->depart($user, $reason);
        }
    }
}
