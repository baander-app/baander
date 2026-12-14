<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\DTO\GuestSetupInvitation;
use App\Auth\Application\DTO\GuestSetupLink;
use App\Auth\Application\DTO\GuestSetupRefusal;
use App\Auth\Application\DTO\GuestSetupTokenRecord;
use App\Auth\Application\DTO\RevokedSessions;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Application\Port\GuestSetupTokenRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Issues and redeems the setup links of guest accounts.
 *
 * A link carries 32 random bytes; the store keeps their SHA-256 hash. One link is outstanding
 * per guest, for 24 hours. Issuing one replaces the guest's sign-in: under the user row's lock
 * it removes their passkeys, password and TOTP, and advances the credential epoch, which
 * signs them out everywhere. A redemption captures the epoch when it checks the token, and the
 * session it issues is fenced on that epoch, so a redemption that races a new link issues
 * nothing.
 */
final readonly class GuestSetupLinks
{
    public const int LIFETIME_SECONDS = 86400;

    public function __construct(
        private GuestSetupTokenRepositoryInterface $tokens,
        private UserRepositoryInterface $users,
        private PasskeyRepositoryInterface $passkeys,
        private CredentialChangeRevoker $credentialChangeRevoker,
        #[Autowire(env: 'APP_URL')]
        private string $appUrl,
    ) {
    }

    /**
     * Requires an open transaction, which the caller commits; it closes the returned sessions'
     * connections after the commit.
     *
     * @return array{GuestSetupLink, RevokedSessions}
     */
    public function issue(User $guest): array
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = new DateTimeImmutable(sprintf('+%d seconds', self::LIFETIME_SECONDS));
        $current = $guest;
        $sessions = $this->credentialChangeRevoker->revokeSessions($guest, null, function () use ($guest, $token, $expiresAt, &$current): void {
            $current = $this->removeSignIn($guest);
            $this->tokens->issue($guest->getId(), $token, $expiresAt);
        });
        $url = sprintf('%s/guest-setup#token=%s', rtrim($this->appUrl, '/'), rawurlencode($token));

        return [new GuestSetupLink($current, $url, $expiresAt), $sessions];
    }

    /**
     * The guest the token sets up, as of now.
     *
     * @throws GuestSetupRefusedException when the token was used, expired, or sets up no enabled guest account
     */
    public function guestFor(string $token, DateTimeImmutable $at): User
    {
        return $this->check($token, $at)[0];
    }

    /**
     * What the setup page shows for the token; spends nothing.
     *
     * @throws GuestSetupRefusedException when the token was used, expired, or sets up no enabled guest account
     */
    public function invitation(string $token, DateTimeImmutable $at): GuestSetupInvitation
    {
        [$guest, $record] = $this->check($token, $at);

        return new GuestSetupInvitation($guest->getName(), $record->expiresAt);
    }

    /**
     * Spends the guest's token inside the transaction that writes their first credential.
     *
     * @throws GuestSetupRefusedException when another redemption spent it first, or a new link replaced it
     */
    public function spend(User $guest, string $token, DateTimeImmutable $at): void
    {
        if (!$this->tokens->spend($guest->getId(), $token, $at)) {
            throw $this->refusal($token, $at);
        }
    }

    /** Why the token no longer sets its guest up, as of the last commit; invalid when it still would. */
    public function refusal(string $token, DateTimeImmutable $at): GuestSetupRefusedException
    {
        try {
            $this->guestFor($token, $at);
        } catch (GuestSetupRefusedException $refused) {
            return $refused;
        }

        return GuestSetupRefusedException::because(GuestSetupRefusal::Invalid);
    }

    /**
     * @return array{User, GuestSetupTokenRecord}
     *
     * @throws GuestSetupRefusedException
     */
    private function check(string $token, DateTimeImmutable $at): array
    {
        $record = $this->tokens->find($token) ?? throw GuestSetupRefusedException::because(GuestSetupRefusal::Invalid);
        $refusal = $record->refusalAt($at);
        if ($refusal !== null) {
            throw GuestSetupRefusedException::because($refusal);
        }

        $guest = $this->users->findByUuid($record->userId);
        if ($guest === null || !$guest->isGuest() || $guest->isAccessEndedAt($at)) {
            throw GuestSetupRefusedException::because(GuestSetupRefusal::Invalid);
        }

        return [$guest, $record];
    }

    /** Removes the guest's passkeys, password and TOTP, as of the row lock the caller holds. */
    private function removeSignIn(User $guest): User
    {
        $locked = $this->users->lockAndFind($guest->getId())
            ?? throw new \LogicException(sprintf('User %s vanished while its setup link was issued.', $guest->getId()->toString()));
        $locked->removeSignInCredentials();
        $this->users->save($locked);
        $this->users->clearTotpStep($locked->getId());
        foreach ($this->passkeys->forUser($locked->getId()) as $passkey) {
            $this->passkeys->remove($passkey);
        }

        return $locked;
    }
}
