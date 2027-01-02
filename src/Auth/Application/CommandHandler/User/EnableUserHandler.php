<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Enables a disabled account. Enabling an enabled account succeeds without change.
 *
 * Sessions revoked when the account was disabled stay revoked; the user signs in again. The user is read under the
 * lock of the row, because an account whose deletion began meanwhile stays disabled.
 */
final readonly class EnableUserHandler
{
    public function __construct(
        private UserLookup $userLookup,
        private UserRepositoryInterface $userRepository,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return User the enabled user
     *
     * @throws UserNotFoundException when no user has the email address or public ID, or the user is being deleted
     */
    #[AsMessageHandler]
    public function __invoke(EnableUserCommand $command): User
    {
        $identifier = $command->getIdentifier();
        $found = $this->userLookup->byIdentifier($identifier);
        if (!$found->isDisabled()) {
            return $found;
        }

        return $this->transaction->run(function () use ($identifier, $found): User {
            $user = $this->userRepository->lockAndFind($found->getId());
            if ($user === null || $user->isBeingDeleted()) {
                throw UserNotFoundException::forIdentifier($identifier);
            }
            $user->enable();
            $this->userRepository->save($user);

            return $user;
        });
    }
}
