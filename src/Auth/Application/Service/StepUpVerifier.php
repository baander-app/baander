<?php

declare(strict_types=1);

namespace App\Auth\Application\Service;

use App\Auth\Application\DTO\PasskeyStepUp;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Exception\StepUpFailedException;
use App\Auth\Application\Exception\StepUpRateLimitedException;
use App\Auth\Application\Exception\TotpSecretUnavailableException;
use App\Auth\Application\Port\PasskeyVerifierInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\StepUpAttemptThrottleInterface;
use App\Auth\Application\Port\TotpVerifierInterface;
use App\Auth\Domain\Model\Passkey\Passkey;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use Baander\RedisRateLimiter\Exception\RateLimiterUnavailableException;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Confirms that the signed-in user is present before a sensitive change of their own: their
 * current password, plus a current TOTP code when TOTP is on, or an assertion from one of
 * their passkeys whose authenticator verified the user. The code's time step and the
 * passkey's challenge are spent, so either confirms one change only. Every attempt counts
 * against the account's step-up limit, checked before anything else.
 */
final readonly class StepUpVerifier
{
    public function __construct(
        private StepUpAttemptThrottleInterface $throttle,
        private PasswordHasherInterface $passwordHasher,
        private TotpVerifierInterface $totpVerifier,
        private PasskeyRepositoryInterface $passkeys,
        private PasskeyVerifierInterface $passkeyVerifier,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws StepUpRateLimitedException           when the account has used up its attempts
     * @throws RateLimiterUnavailableException      when the limit cannot be checked
     * @throws PasskeyChallengeUnavailableException when the passkey challenge store does not answer
     * @throws StepUpFailedException                when the proof does not confirm the user
     */
    public function verify(User $user, StepUpProof $proof): void
    {
        $this->throttle->acquire($user->getId());

        $confirmed = match (true) {
            $proof instanceof PasswordStepUp => $this->passwordConfirms($user, $proof),
            $proof instanceof PasskeyStepUp => $this->passkeyConfirms($user, $proof),
        };
        if (!$confirmed) {
            throw StepUpFailedException::create();
        }
    }

    /**
     * A wrong password never reaches the code check, so it cannot spend a step. An account
     * without a password, one that signs in with passkeys only, has none to confirm with.
     */
    private function passwordConfirms(User $user, PasswordStepUp $proof): bool
    {
        $hash = $user->getPassword();

        return $hash !== null
            && $this->passwordHasher->verify($proof->password, $hash)
            && $this->totpConfirms($user, $proof->totpCode);
    }

    private function totpConfirms(User $user, ?string $code): bool
    {
        if (!$user->hasTotp()) {
            return true;
        }
        if ($code === null || $code === '') {
            return false;
        }

        try {
            return $this->totpVerifier->verifyAndSpend($user, $code);
        } catch (TotpSecretUnavailableException) {
            $this->logger->warning('Step-up refused: the stored TOTP secret cannot be decrypted with AUTH_TOTP_ENCRYPTION_KEY. Reset the account\'s TOTP to let it confirm changes.', [
                'user_id' => $user->getPublicId()->toString(),
            ]);

            return false;
        }
    }

    /**
     * The challenge must have been issued to this user and the credential must be one of
     * theirs. A passkey stands in for the password and the code only when its authenticator
     * verified the user, so that flag is required whether or not TOTP is on.
     */
    private function passkeyConfirms(User $user, PasskeyStepUp $proof): bool
    {
        $userHandle = $user->getPublicId()->toString();
        // Spent first: whatever happens below, the challenge cannot be tried again.
        $options = $this->passkeyVerifier->consumeStepUpChallenge($userHandle, $proof->challengeKey);
        $passkey = $options === null ? null : $this->ownPasskey($user, $proof->response);
        if ($options === null || $passkey === null) {
            return false;
        }

        try {
            $verified = $this->passkeyVerifier->verifyAuthenticationResponse(
                $proof->response,
                $options,
                $this->passkeyVerifier->credentialRecordFromArray($passkey->getData(), $passkey->getCounter()),
                true,
                $userHandle,
            );
        } catch (\Throwable $refused) {
            $this->logger->info('Passkey step-up refused.', ['user_id' => $userHandle, 'exception' => $refused]);

            return false;
        }
        if (!$passkey->counterFollows($verified->counter)) {
            $this->logger->warning('Passkey step-up refused: the signature counter did not increase, so the authenticator may be cloned.', ['user_id' => $userHandle]);

            return false;
        }

        $passkey->updateCounter($verified->counter);
        $this->passkeys->markUsed($passkey);

        return true;
    }

    /** @param array<string, mixed> $response */
    private function ownPasskey(User $user, array $response): ?Passkey
    {
        try {
            $credentialId = PasskeyCredentialId::ofAssertion($response);
        } catch (RuntimeException) {
            return null;
        }

        return array_find(
            $this->passkeys->forUser($user->getId()),
            static fn (Passkey $passkey): bool => hash_equals($passkey->getCredentialId(), $credentialId),
        );
    }
}
