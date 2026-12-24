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
 * The transaction first locks the user's row FOR NO KEY UPDATE and reads the user under that
 * lock (lockAndFind()), then redeems the token: every writer of a user's token rows locks the
 * user's row first, so a verification waits for a deletion, an email change or a reset at that
 * row while it holds no token row. Every decision is made on the locked copy, and only that copy
 * is saved. A deleted account, a guest past its expiry, and a disabled account verifying its
 * current address or asking for one another account took are refused with the token spent. A
 * pending address is confirmed through CredentialChangeRevoker: a requesting session that
 * another change ended is refused there, and a disabled account is refused inside the change;
 * both refusals roll back, so the token stays redeemable.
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
            $user = $this->userRepository->lockAndFind($userId);
            if ($user === null) {
                return false;
            }

            $now = new \DateTimeImmutable();
            $address = $this->emailVerificationTokenRepository->redeem($token, $userId, $now);
            if ($address === null && $this->emailVerificationTokenRepository->isLiveForAnotherUser($token, $userId, $now)) {
                throw new VerificationLinkOtherAccountException();
            }
            if ($address === null || $user->isGuestExpiredAt($now)) {
                return false;
            }

            $current = $user->getEmail();
            if ($current !== null && Email::fromString($current)->equals($address)) {
                if ($user->isDisabled()) {
                    return false;
                }
                if (!$user->isEmailVerified()) {
                    $this->verifyCurrentAddress($user, $address);
                }

                return true;
            }

            if ($user->getPendingEmail() === null || !Email::fromString($user->getPendingEmail())->equals($address)) {
                return false;
            }

            $this->userRepository->lockEmail($address);
            if ($this->userRepository->existsWithEmail($address)) {
                if (!$user->isDisabled()) {
                    $user->discardPendingEmail();
                    $this->userRepository->save($user);
                }

                return false;
            }

            /** @var Email|null $previous */
            $previous = null;
            $sessions = $this->credentialChangeRevoker->revokeSessions(
                $user,
                $command->currentAccessTokenId,
                function () use ($user, $address, &$previous): void {
                    $previous = $this->confirmPendingAddress($user, $address);
                },
            );
            $changed = [$user, $previous, $sessions];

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

    private function verifyCurrentAddress(User $user, Email $address): void
    {
        $user->verifyEmail();
        $this->userRepository->save($user);
        $this->eventDispatcher->dispatch(new EmailVerified(userId: $user->getId(), email: $address));
    }

    /**
     * Runs as CredentialChangeRevoker's change, under the user's row lock.
     *
     * @return Email|null the user's previous address (none for a guest account set up without one)
     *
     * @throws EmailVerificationException when the account is disabled
     */
    private function confirmPendingAddress(User $user, Email $address): ?Email
    {
        if ($user->isAccessEndedAt(new \DateTimeImmutable())) {
            throw EmailVerificationException::invalid();
        }

        $previous = $user->getEmail();
        $user->confirmPendingEmail();
        $this->userRepository->save($user);
        $this->eventDispatcher->dispatch(new EmailVerified(userId: $user->getId(), email: $address));

        return $previous === null ? null : Email::fromString($previous);
    }
}
