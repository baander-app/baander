<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\CompleteGuestPasskeySetupCommand;
use App\Auth\Application\DTO\GuestSetupSession;
use App\Auth\Application\Exception\GuestPasskeySetupRefusedException;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Port\PasskeyRegistrationInterface;
use App\Auth\Application\Service\GuestSetupLinks;
use App\Auth\Application\Service\GuestSetupSessions;
use App\Auth\Domain\Event\Passkey\PasskeyRegistered;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\Passkey\Passkey;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Webauthn\CredentialRecord;

/**
 * Completes a guest's setup with a passkey: verifies the ceremony against the challenge issued
 * for the guest, then spends the link, stores the passkey and starts the first session in one
 * transaction.
 */
final readonly class CompleteGuestPasskeySetupHandler
{
    public function __construct(
        private GuestSetupLinks $links,
        private GuestSetupSessions $sessions,
        private PasskeyRegistrationInterface $ceremony,
        private PasskeyRepositoryInterface $passkeys,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @throws GuestSetupRefusedException            when the link was used, expired, or is not valid
     * @throws GuestPasskeySetupRefusedException     when the challenge or the authenticator's answer is refused
     * @throws PasskeyChallengeUnavailableException when the challenge store is unavailable
     */
    #[AsMessageHandler]
    public function __invoke(CompleteGuestPasskeySetupCommand $command): GuestSetupSession
    {
        $checkedAt = new DateTimeImmutable();
        $guest = $this->links->guestFor($command->token, $checkedAt);
        $record = $this->verify($guest, $command);
        $passkey = Passkey::create(
            Uuid::generate(),
            $command->name,
            self::base64UrlEncode($record->publicKeyCredentialId),
            $this->ceremony->credentialRecordToArray($record),
            $record->counter,
        );
        if ($this->passkeys->ofCredentialId($passkey->getCredentialId()) !== null) {
            throw GuestPasskeySetupRefusedException::registrationFailed(new \RuntimeException('A passkey with this credential ID already exists.'));
        }

        $tokens = $this->sessions->start(
            $guest,
            $command->token,
            $checkedAt,
            SignInGrant::Passkey,
            $command->dpopJkt,
            fn () => $this->store($guest, $passkey),
            $command->ipAddress,
            $command->userAgent,
            $command->clientFingerprint,
        );

        return new GuestSetupSession($tokens, $guest);
    }

    private function verify(User $guest, CompleteGuestPasskeySetupCommand $command): CredentialRecord
    {
        try {
            $expected = $this->ceremony->consumeRegistrationChallenge($guest->getPublicId()->toString(), $command->challengeKey);
        } catch (PasskeyChallengeUnavailableException $unavailable) {
            throw $unavailable;
        } catch (\Throwable $invalid) {
            throw GuestPasskeySetupRefusedException::invalidChallenge($invalid);
        }

        try {
            $record = $this->ceremony->verifyRegistrationResponse($command->response, $expected);
        } catch (\Throwable $failed) {
            throw GuestPasskeySetupRefusedException::registrationFailed($failed);
        }

        if (!hash_equals($guest->getPublicId()->toString(), $record->userHandle)) {
            throw GuestPasskeySetupRefusedException::registrationFailed(new \RuntimeException('Credential owner does not match its registered user handle.'));
        }

        return $record;
    }

    private function store(User $guest, Passkey $passkey): void
    {
        $this->passkeys->save($passkey, $guest->getId());
        $this->eventDispatcher->dispatch(new PasskeyRegistered(
            userId: $guest->getId(),
            passkeyId: $passkey->getId(),
            credentialId: $passkey->getCredentialId(),
            name: $passkey->getName(),
        ));
    }

    private static function base64UrlEncode(string $data): string
    {
        $base64 = base64_encode($data);

        return rtrim(strtr($base64, '+/', '-_'), '=');
    }
}
