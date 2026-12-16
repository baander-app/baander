<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\DTO\HashedPassword;
use App\Auth\Application\DTO\RevokedSessions;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\PasswordPolicyException;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Auth\Domain\Event\PasswordChanged;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Sets a user's password and ends what the old password granted.
 *
 * Every password change goes through here: redeeming a reset token, an operator reset and
 * the user's own change. The caller hashes the new password first (hash()), outside any
 * transaction, and passes it to change().
 *
 * In change(), CredentialChangeRevoker locks the user's row, refuses a change whose session
 * another change already ended, and then removes any outstanding reset token, saves the new
 * password, advances the credential epoch and revokes every other session. The user's row comes
 * before the reset token's row, as in every writer of a user's token rows, so a change racing a
 * reset redemption waits at the user's row instead of deadlocking. Issuance and refresh lock that
 * row and compare epochs, so a login or grant whose credential was proved before the change
 * either committed before it, and the revocation catches its tokens, or waits for it and is
 * refused. PasswordChanged is recorded in the same transaction; Notification turns it into a
 * security notice. The caller closes the revoked sessions' WebSocket connections once its
 * transaction has committed (CredentialChangeRevoker::closeConnections()).
 */
final readonly class PasswordChanger
{
    public function __construct(
        private PasswordHasherInterface $passwordHasher,
        private UserRepositoryInterface $userRepository,
        private CredentialChangeRevoker $credentialChangeRevoker,
        private TransactionPortInterface $transaction,
        private EventDispatcherInterface $eventDispatcher,
        private PasswordResetTokenRepositoryInterface $passwordResetTokens,
    ) {
    }

    /**
     * Checks the new password against the policy and hashes it. Call it before opening a
     * transaction: Argon2id is deliberately slow.
     *
     * @throws PasswordPolicyException when the password breaks PasswordPolicy
     */
    public function hash(string $plainPassword): HashedPassword
    {
        PasswordPolicy::assertAcceptable($plainPassword);

        return new HashedPassword($this->passwordHasher->hash($plainPassword));
    }

    /**
     * @param string|null $keptAccessTokenId the token id of the access token the change was
     *                                       requested with: that session stays signed in,
     *                                       moved to the new credential epoch. Null signs out
     *                                       every session.
     *
     * @throws CredentialsChangedException when the kept session was ended by another change first
     */
    #[\NoDiscard('Close the revoked sessions\' connections once the transaction has committed.')]
    public function change(User $user, HashedPassword $password, ?string $keptAccessTokenId = null): RevokedSessions
    {
        return $this->transaction->run(fn (): RevokedSessions => $this->credentialChangeRevoker->revokeSessions(
            $user,
            $keptAccessTokenId,
            fn () => $this->savePassword($user, $password),
        ));
    }

    private function savePassword(User $user, HashedPassword $password): void
    {
        $this->passwordResetTokens->revokeForUser($user->getId());
        $user->changePassword($password->hash);
        $this->userRepository->save($user);
        $email = $user->getEmail();
        $this->eventDispatcher->dispatch(new PasswordChanged($user->getId(), $email === null ? null : Email::fromString($email)));
    }
}
