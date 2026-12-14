<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\Totp;

use App\Auth\Application\Command\Totp\StartTotpSetupCommand;
use App\Auth\Application\DTO\TotpSetup;
use App\Auth\Application\Exception\EmailUnverifiedException;
use App\Auth\Application\Exception\TotpChangeRefusal;
use App\Auth\Application\Exception\TotpChangeRefusedException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Port\TotpVerifierInterface;
use App\Auth\Application\Service\PendingTotpSecrets;
use App\Auth\Application\Service\StepUpVerifier;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Starts TOTP setup: refuses while TOTP is on, which only step-up with a current code turns off, and
 * for an unverified email address, confirms the current password, and holds a new secret for the user until enable confirms it.
 * Returns the secret with the account name the authenticator app shows.
 */
final readonly class StartTotpSetupHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private TotpVerifierInterface $totpVerifier,
        private PendingTotpSecrets $pendingSecrets,
        private StepUpVerifier $stepUp,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(StartTotpSetupCommand $command): TotpSetup
    {
        $userId = Uuid::fromString($command->getUserId());
        $user = $this->userRepository->findByUuid($userId) ?? throw UserNotFoundException::forIdentifier($userId->toString());
        if ($user->hasTotp()) {
            throw new TotpChangeRefusedException(TotpChangeRefusal::AlreadyEnabled);
        }
        // Before step-up, so an unverified account spends none of its attempts.
        EmailUnverifiedException::unlessVerified($user);
        $this->stepUp->verify($user, $command->getCurrentPassword(), null);

        $secret = $this->totpVerifier->generateSecret();
        $this->pendingSecrets->hold($userId, $secret);

        return new TotpSetup($secret, self::accountLabel($user));
    }

    /**
     * The confirmed address, else the display name: a guest's address stays pending until its
     * link is used. The otpauth key URI separates issuer and account name with a colon, encoded
     * or not, so each colon in the name becomes one space, with the spaces around it.
     */
    private static function accountLabel(User $user): string
    {
        $parts = explode(':', $user->getEmail() ?? $user->getName());

        return implode(' ', array_map(trim(...), $parts));
    }
}
