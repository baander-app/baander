<?php

declare(strict_types=1);

namespace App\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\CreateUserCommand;
use App\Auth\Application\Exception\EmailAddressInUseException;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Domain\Event\UserCreatedByOperator;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Notification\Application\DTO\SeedDefaultPreferencesCommand;
use App\Shared\Application\Port\TransactionPortInterface;
use InvalidArgumentException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final class CreateUserHandler
{
    private const ALLOWED_ROLES = ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];

    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly PasswordHasherInterface $passwordHasher,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly MessageBusInterface $bus,
        private readonly TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws EmailAddressInUseException when another account uses the address
     * @throws InvalidArgumentException   for a role that does not exist
     */
    #[AsMessageHandler]
    public function __invoke(CreateUserCommand $command): User
    {
        foreach ($command->getRoles() as $role) {
            if (!in_array($role, self::ALLOWED_ROLES, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid role "%s". Allowed roles: %s',
                    $role,
                    implode(', ', self::ALLOWED_ROLES),
                ));
            }
        }

        $hashedPassword = $this->passwordHasher->hash($command->getPlainPassword());
        $user = User::createByOperator(
            $command->getEmail(),
            $hashedPassword,
            $command->getName(),
            $command->getRoles(),
        );

        return $this->transaction->run(function () use ($user, $command): User {
            $this->userRepository->lockEmail($command->getEmail());
            if ($this->userRepository->existsWithEmail($command->getEmail())) {
                throw EmailAddressInUseException::create();
            }
            $this->userRepository->save($user);

            $this->bus->dispatch(new SeedDefaultPreferencesCommand(
                userId: $user->getId(),
            ));

            $this->eventDispatcher->dispatch(new UserCreatedByOperator(
                userId: $user->getId(),
                publicId: $user->getPublicId(),
                email: $command->getEmail(),
                name: $user->getName(),
                roles: $user->getRoles(),
            ));

            return $user;
        });
    }
}
