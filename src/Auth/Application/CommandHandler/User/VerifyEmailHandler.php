<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\VerifyEmailCommand;
use App\Auth\Application\DTO\RevokedSessions;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\EmailVerificationException;
use App\Auth\Application\Exception\VerificationLinkOtherAccountException;
use App\Auth\Application\Port\EmailChangeNoticeInterface;
use App\Auth\Application\Port\EmailVerificationTokenRepositoryInterface;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Domain\Event\EmailVerified;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Verifies an email address with a single-use token, for the signed-in user it was sent to.
 *
 * Holding the link is not enough: only a session of the account the token was issued to
 * redeems it. Another account's valid token is refused with an answer of its own and left in
 * place, so its own account can still use the link.
 *
 * Redemption deletes the token in the same transaction that marks the address verified and
 * records EmailVerified, so a failed commit leaves the token redeemable. A token verifies only
 * the address it was issued for: the account's current address, or the pending address of a
 * self-service email change. Redeeming the second kind makes the pending address the
 * account's verified address, unless another account uses it by then; that redemption fails
 * like an invalid token and drops the pending change. A confirmed change ends every other
 * session of the user through CredentialChangeRevoker and keeps the one that opened the link;
 * once it has committed, the ended sessions' connections close and the previous address is
 * told of the change.
 *
 * The current address is verified, and a pending one confirmed, on the user as read under its
 * row's FOR NO KEY UPDATE lock (lockAndFind()), which a disable also holds, and only that copy is
 * saved. An account whose access ended while the lock waited is refused; an address already
 * verified takes no lock. A pending address is confirmed under CredentialChangeRevoker's lock;
 * when the access ended or the pending address changed meanwhile, the refusal rolls back, so the
 * token stays redeemable.
 */
final readonly class VerifyEmailHandler
{
    public function __construct(
        private EmailVerificationTokenRepositoryInterface $emailVerificationTokenRepository,
        private UserRepositoryInterface $userRepository,
        private EventDispatcherInterface $eventDispatcher,
        private TransactionPortInterface $transaction,
        private EmailChangeNoticeInterface $emailChangeNotice,
        private CredentialChangeRevoker $credentialChangeRevoker,
    ) {
    }

    /**
     * @return bool true when the link confirmed a pending email change, which ended every
     *              other session of the user
     *
     * @throws EmailVerificationException            for an unknown, expired or used token, a
     *                                               token for an address the account no longer
     *                                               has or no longer asks for, a pending
     *                                               address another account took, or an
     *                                               account whose access ended (disabled, or a
     *                                               guest past its expiry)
     * @throws VerificationLinkOtherAccountException for another account's valid token
     * @throws CredentialsChangedException           when another change ended the requesting
     *                                               session before this one could confirm a
     *                                               pending address
     */
    #[AsMessageHandler]
    public function __invoke(VerifyEmailCommand $command): bool
    {
        $token = trim($command->token);
        if ($token === '') {
            throw EmailVerificationException::invalid();
        }

        $userId = Uuid::fromString($command->userId);
        // An unusable token is still deleted: the transaction commits and the caller is told
        // only that the token is invalid.
        /** @var array{User, Email|null, RevokedSessions}|null $changed the user whose pending address took effect, their previous address (none for a guest account set up without one) and the sessions the change ended */
        $changed = null;
        $verified = $this->transaction->run(function () use ($token, $userId, $command, &$changed): bool {
            $now = new \DateTimeImmutable();
            $address = $this->emailVerificationTokenRepository->redeem($token, $userId, $now);
            if ($address === null && $this->emailVerificationTokenRepository->isLiveForAnotherUser($token, $userId, $now)) {
                throw new VerificationLinkOtherAccountException();
            }

            $user = $address === null ? null : $this->userRepository->findByUuid($userId);
            if ($address === null || $user === null || $user->isAccessEndedAt(new \DateTimeImmutable())) {
                return false;
            }

            $current = $user->getEmail();
            if ($current !== null && Email::fromString($current)->equals($address)) {
                return $user->isEmailVerified() || $this->verifyCurrentAddress($userId, $address);
            }

            if ($user->getPendingEmail() === null || !Email::fromString($user->getPendingEmail())->equals($address)) {
                return false;
            }

            if ($this->userRepository->existsWithEmail($address)) {
                $user->discardPendingEmail();
                $this->userRepository->save($user);

                return false;
            }

            /** @var array{User, Email|null}|null $confirmed */
            $confirmed = null;
            $sessions = $this->credentialChangeRevoker->revokeSessions(
                $user,
                $command->currentAccessTokenId,
                function () use ($userId, $address, &$confirmed): void {
                    $confirmed = $this->confirmPendingAddress($userId, $address);
                },
            );
            $changed = [...$confirmed, $sessions];

            return true;
        });

        if (!$verified) {
            throw EmailVerificationException::invalid();
        }

        if ($changed === null) {
            return false;
        }

        [$user, $previousAddress, $sessions] = $changed;
        $this->credentialChangeRevoker->closeConnections($sessions);
        if ($previousAddress !== null) {
            $this->emailChangeNotice->deliver($user, $previousAddress);
        }

        return true;
    }

    /** @return bool false when the account's access ended before the lock was granted */
    private function verifyCurrentAddress(Uuid $userId, Email $address): bool
    {
        $user = $this->userRepository->lockAndFind($userId);
        if ($user === null || $user->isAccessEndedAt(new \DateTimeImmutable())) {
            return false;
        }
        if ($user->isEmailVerified()) {
            return true;
        }

        $user->verifyEmail();
        $this->userRepository->save($user);
        $this->eventDispatcher->dispatch(new EmailVerified(userId: $user->getId(), email: $address));

        return true;
    }

    /**
     * Runs under CredentialChangeRevoker's lock on the user's row, so lockAndFind() reads the row
     * as that lock found it.
     *
     * @return array{User, Email|null} the user with the address confirmed, and their previous address
     *                                 (none for a guest account set up without one)
     *
     * @throws EmailVerificationException when the account's access ended or its pending address
     *                                    changed before the lock was granted
     */
    private function confirmPendingAddress(Uuid $userId, Email $address): array
    {
        $user = $this->userRepository->lockAndFind($userId);
        $pending = $user?->getPendingEmail();
        if ($user === null || $user->isAccessEndedAt(new \DateTimeImmutable()) || $pending === null || !Email::fromString($pending)->equals($address)) {
            throw EmailVerificationException::invalid();
        }

        $previous = $user->getEmail();
        $user->confirmPendingEmail();
        $this->userRepository->save($user);
        $this->eventDispatcher->dispatch(new EmailVerified(userId: $user->getId(), email: $address));

        return [$user, $previous === null ? null : Email::fromString($previous)];
    }
}
