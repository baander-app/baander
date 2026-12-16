<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security;

use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** @implements UserProviderInterface<SecurityUser> */
final class UserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): SecurityUser
    {
        $email = new Email($identifier);
        $user = $this->userRepository->findByEmail($email);

        if ($user === null) {
            throw new UserNotFoundException(sprintf('User "%s" not found.', $identifier));
        }

        return new SecurityUser(
            $user->getId()->toString(),
            $user->getEmail(),
            $user->getPassword(),
            $user->getRoles(),
        );
    }

    public function refreshUser(UserInterface $user): SecurityUser
    {
        if (!$user instanceof SecurityUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', get_debug_type($user)));
        }

        $userEntity = $this->userRepository->findByUuid(
            Uuid::fromString($user->getId()),
        );

        if ($userEntity === null) {
            throw new UserNotFoundException(sprintf('User with id "%s" not found.', $user->getId()));
        }

        return new SecurityUser(
            $userEntity->getId()->toString(),
            $userEntity->getEmail(),
            $userEntity->getPassword(),
            $userEntity->getRoles(),
        );
    }

    public function supportsClass(string $class): bool
    {
        return SecurityUser::class === $class;
    }

    /**
     * A rehash keeps the password, so it goes through the repository's guarded hash upgrade: one
     * UPDATE of the user's row, which changes nothing once the verified hash was replaced and
     * leaves the reset and verification tokens in place. save() would delete those token rows
     * before it writes the user's row, the reverse of the account lock order.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface|PasswordUpgraderInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof SecurityUser) {
            return;
        }
        $verifiedHash = $user->getPassword();
        if ($verifiedHash === null) {
            return;
        }

        $this->userRepository->upgradePasswordHash(Uuid::fromString($user->getId()), $verifiedHash, $newHashedPassword);
    }
}
