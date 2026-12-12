<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\StartGuestPasskeySetupCommand;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Port\PasskeyRegistrationInterface;
use App\Auth\Application\Service\GuestSetupLinks;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Registration options for a guest's first passkey; the setup link stays unspent. */
final readonly class StartGuestPasskeySetupHandler
{
    public function __construct(
        private GuestSetupLinks $links,
        private PasskeyRegistrationInterface $passkeys,
    ) {
    }

    /**
     * @return array{challengeKey: string, options: array<string, mixed>}
     *
     * @throws GuestSetupRefusedException            when the link was used, expired or is not valid
     * @throws PasskeyChallengeUnavailableException when the challenge store is unavailable
     */
    #[AsMessageHandler]
    public function __invoke(StartGuestPasskeySetupCommand $command): array
    {
        $guest = $this->links->guestFor($command->token, new DateTimeImmutable());

        return $this->passkeys->createRegistrationOptions($guest->getPublicId()->toString(), $guest->getName());
    }
}
