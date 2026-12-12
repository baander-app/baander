<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\CompleteGuestPasswordSetupCommand;
use App\Auth\Application\DTO\GuestSetupSession;
use App\Auth\Application\DTO\HashedPassword;
use App\Auth\Application\DTO\IssuedEmailVerificationToken;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Application\Exception\PasswordPolicyException;
use App\Auth\Application\Service\EmailVerificationIssuer;
use App\Auth\Application\Service\GuestSetupLinks;
use App\Auth\Application\Service\GuestSetupSessions;
use App\Auth\Application\Service\PasswordChanger;
use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\Email;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Completes a guest's setup with a password: spends the link, stores the password, holds the
 * address as pending and starts the first session in one transaction, then sends the address
 * its verification link.
 *
 * The address becomes the guest's sign-in name when its link is used, as with a self-service
 * email change. Whether another account uses the address is not checked here, so the setup
 * does the same work and gets the same answer either way; the verification link fails if the
 * address is taken when it is used.
 */
final readonly class CompleteGuestPasswordSetupHandler
{
    public function __construct(
        private GuestSetupLinks $links,
        private GuestSetupSessions $sessions,
        private PasswordChanger $passwords,
        private UserRepositoryInterface $users,
        private EmailVerificationIssuer $verification,
    ) {
    }

    /**
     * @throws GuestSetupRefusedException when the link was used, expired, or is not valid
     * @throws InvalidInputException      when the address is not a valid email address
     * @throws PasswordPolicyException    when the password breaks the password policy
     */
    #[AsMessageHandler]
    public function __invoke(CompleteGuestPasswordSetupCommand $command): GuestSetupSession
    {
        $address = self::address($command->email);
        $checkedAt = new DateTimeImmutable();
        $guest = $this->links->guestFor($command->token, $checkedAt);
        // Argon2id is deliberately slow, so the hash is computed before the row is locked.
        $password = $this->passwords->hash($command->password);

        $issued = null;
        $tokens = $this->sessions->start(
            $guest,
            $command->token,
            $checkedAt,
            SignInGrant::Password,
            $command->dpopJkt,
            function () use (&$guest, &$issued, $password, $address): void {
                [$guest, $issued] = $this->store($guest, $password, $address);
            },
            $command->ipAddress,
            $command->userAgent,
            $command->clientFingerprint,
        );
        $this->verification->deliver($guest, $issued);

        return new GuestSetupSession($tokens, $guest);
    }

    private static function address(string $email): Email
    {
        try {
            return new Email($email);
        } catch (\InvalidArgumentException $invalid) {
            throw new InvalidInputException('Invalid email address.', ['email' => ['Invalid email address.']], $invalid);
        }
    }

    /** @return array{User, IssuedEmailVerificationToken|null} */
    private function store(User $guest, HashedPassword $password, Email $address): array
    {
        $locked = $this->users->lockAndFind($guest->getId())
            ?? throw new \LogicException(sprintf('User %s vanished while it was set up.', $guest->getId()->toString()));
        $locked->changePassword($password->hash);
        $locked->requestEmailChange($address);
        $this->users->save($locked);

        return [$locked, $this->verification->issue($locked)];
    }
}
