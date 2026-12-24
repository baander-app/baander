<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\ChangeEmailCommand;
use App\Auth\Application\Exception\EmailAddressInUseException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Port\EmailChangeNoticeInterface;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An operator's email change, from the admin panel or the CLI.
 *
 * The new address takes effect at once and counts as verified, and it replaces any change the
 * user had pending. Saving the user ends the reset and verification tokens issued for the old
 * address (UserRepositoryInterface::save). The old address is told of the change once it has
 * committed.
 *
 * The user is looked up before the transaction, so an unknown one is reported at once. The
 * change itself is decided and made on the user as read under its row's FOR NO KEY UPDATE lock
 * (lockAndFind()), which every writer of a user's token rows takes before it touches them, and
 * that copy is returned and named in the notice.
 */
final readonly class ChangeEmailHandler
{
    public function __construct(
        private UserLookup $users,
        private UserRepositoryInterface $userRepository,
        private EmailChangeNoticeInterface $notice,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return User the user with the new address
     *
     * @throws UserNotFoundException      when no user has the email address or public ID
     * @throws EmailAddressInUseException when another account uses the new address
     * @throws \InvalidArgumentException  when the new address is not a valid email address
     */
    #[AsMessageHandler]
    public function __invoke(ChangeEmailCommand $command): User
    {
        $user = $this->users->byIdentifier($command->identifier);
        $email = new Email($command->email);

        [$locked, $notify] = $this->transaction->run(
            /** @return array{User, Email|null} */
            function () use ($user, $email, $command): array {
                $locked = $this->userRepository->lockAndFind($user->getId()) ?? throw UserNotFoundException::forIdentifier($command->identifier);
                $previous = self::address($locked->getEmail());
                if ($previous !== null && $email->equals($previous)) {
                    return [$locked, null];
                }
                $this->userRepository->lockEmail($email);
                if ($this->userRepository->existsWithEmail($email)) {
                    throw EmailAddressInUseException::create();
                }

                $locked->assignVerifiedEmail($email);
                $this->userRepository->save($locked);

                // A guest account set up without an address has no previous address to tell.
                return [$locked, $previous];
            },
        );
        if ($notify !== null) {
            $this->notice->deliver($locked, $notify);
        }

        return $locked;
    }

    private static function address(?string $email): ?Email
    {
        return $email === null ? null : Email::fromString($email);
    }
}
