<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\ExtendGuestAccountCommand;
use App\Auth\Application\Exception\NotAGuestAccountException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Gives a guest more time, counted from the later of now and the current expiry, under the
 * user row's lock. It does not enable a guest whose expiry disabled the account.
 */
final readonly class ExtendGuestAccountHandler
{
    public function __construct(
        private UserLookup $userLookup,
        private UserRepositoryInterface $users,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws UserNotFoundException     when no user has the email address or public ID
     * @throws NotAGuestAccountException when the account is not a guest account
     */
    #[AsMessageHandler]
    public function __invoke(ExtendGuestAccountCommand $command): User
    {
        $userId = $this->userLookup->byIdentifier($command->identifier)->getId();

        return $this->transaction->run(function () use ($userId, $command): User {
            $guest = $this->users->lockAndFind($userId) ?? throw UserNotFoundException::forIdentifier($command->identifier);
            if (!$guest->isGuest()) {
                throw NotAGuestAccountException::forIdentifier($command->identifier);
            }

            $guest->extendGuestAccess($command->expiry, new DateTimeImmutable());
            $this->users->save($guest);

            return $guest;
        });
    }
}
