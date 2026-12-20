<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\Subsonic;

use App\Auth\Application\DTO\SubsonicAccount;
use App\Auth\Application\Exception\PasswordPolicyException;
use App\Auth\Application\Port\LoginFailureThrottleInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\SubsonicAuthenticationInterface;
use App\Auth\Application\Port\SubsonicCredentialAdministrationInterface;
use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Application\Service\PasswordPolicy;
use App\Auth\Domain\Model\SubsonicCredential;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\SubsonicCredentialRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;

/**
 * Subsonic protocol authentication and the app-specific credential it checks. Password attempts
 * count against the account's login failure allowance; token attempts use only the decrypted
 * Subsonic secret and no account hash, so they do not run the password hasher.
 */
final class SubsonicAuthenticator implements SubsonicAuthenticationInterface, SubsonicCredentialAdministrationInterface
{
    private ?string $dummyHash = null;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordHasherInterface $passwordHasher,
        private readonly SubsonicCredentialRepositoryInterface $credentials,
        private readonly SubsonicCredentialCipherInterface $cipher,
        private readonly LoginFailureThrottleInterface $throttle,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function authenticatePassword(string $username, string $password): ?SubsonicAccount
    {
        if ($username === '' || $password === '') {
            return null;
        }
        $address = $this->email($username);
        if ($address === null) {
            return null;
        }
        if ($this->throttle->reserve($address) !== null) {
            $this->logger->warning('Subsonic login per-account failure limit exceeded.');

            return null;
        }

        $user = $this->users->findByEmail($address);
        if ($user === null) {
            $this->passwordHasher->verify($password, $this->dummyHash());
            $this->logger->debug('Subsonic password authentication failed: user not found.');

            return null;
        }

        $valid = $this->matchesSubsonicPassword($user, $password);
        if (!$valid) {
            $hash = $user->getPassword();
            $valid = $this->passwordHasher->verify($password, $hash ?? $this->dummyHash()) && $hash !== null;
        }
        if (!$valid) {
            $this->logger->debug('Subsonic password authentication failed: invalid password.', ['user_id' => $user->getPublicId()->toString()]);

            return null;
        }
        if ($user->isAccessEndedAt(new DateTimeImmutable())) {
            $this->throttle->refund($address);
            $this->logger->debug('Subsonic password authentication failed: account disabled or guest expired.', ['user_id' => $user->getPublicId()->toString()]);

            return null;
        }
        $this->throttle->refund($address);

        return self::account($user);
    }

    public function authenticateToken(string $username, string $salt, string $token): ?SubsonicAccount
    {
        if ($username === '' || $salt === '' || preg_match('/\A[0-9a-fA-F]{32}\z/D', $token) !== 1) {
            return null;
        }
        $address = $this->email($username);
        if ($address === null) {
            return null;
        }
        if ($this->throttle->reserve($address) !== null) {
            $this->logger->warning('Subsonic login per-account failure limit exceeded.');

            return null;
        }

        $user = $this->users->findByEmail($address);
        $credential = $user === null ? null : $this->credentials->findByUserId($user->getId());
        $password = $credential === null ? null : $this->cipher->open($credential->getPasswordCiphertext());
        $expected = $password === null ? null : md5($password . $salt);
        if ($expected === null || !hash_equals($expected, strtolower($token))) {
            $this->logger->debug('Subsonic token authentication failed.');

            return null;
        }
        if ($user->isAccessEndedAt(new DateTimeImmutable())) {
            $this->throttle->refund($address);
            $this->logger->debug('Subsonic token authentication failed: account disabled or guest expired.', ['user_id' => $user->getPublicId()->toString()]);

            return null;
        }
        $this->throttle->refund($address);

        return self::account($user);
    }

    public function setPassword(string $identifier, string $password): array
    {
        try {
            PasswordPolicy::assertAcceptable($password);
        } catch (PasswordPolicyException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }
        $user = $this->findUser($identifier);
        $now = new DateTimeImmutable();
        $existing = $this->credentials->findByUserId($user->getId());
        if ($existing === null) {
            $this->credentials->save(SubsonicCredential::create($user->getId(), $this->cipher->seal($password), $now));
        } else {
            $existing->replacePassword($this->cipher->seal($password), $now);
            $this->credentials->save($existing);
        }

        return ['userId' => $user->getId(), 'email' => $user->getEmail() ?? $identifier];
    }

    public function clearPassword(string $identifier): array
    {
        $user = $this->findUser($identifier);

        return [
            'userId' => $user->getId(),
            'email' => $user->getEmail() ?? $identifier,
            'removed' => $this->credentials->deleteByUserId($user->getId()),
        ];
    }

    private function matchesSubsonicPassword(User $user, string $password): bool
    {
        $credential = $this->credentials->findByUserId($user->getId());
        if ($credential === null) {
            return false;
        }
        $stored = $this->cipher->open($credential->getPasswordCiphertext());

        return $stored !== null && hash_equals($stored, $password);
    }

    private function findUser(string $identifier): User
    {
        $address = $this->email($identifier);
        $user = $address === null ? null : $this->users->findByEmail($address);
        if ($user === null) {
            try {
                $user = $this->users->findByPublicId(PublicId::fromString($identifier));
            } catch (\InvalidArgumentException) {
                $user = null;
            }
        }
        if ($user === null) {
            throw new NotFoundException('No account matches ' . $identifier . '.');
        }

        return $user;
    }

    private function email(string $username): ?Email
    {
        try {
            return new Email(trim($username));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function account(User $user): SubsonicAccount
    {
        return new SubsonicAccount($user->getId(), $user->getEmail() ?? '', $user->getName(), $user->getRoles());
    }

    private function dummyHash(): string
    {
        return $this->dummyHash ??= $this->passwordHasher->hash(random_bytes(16) |> bin2hex(...));
    }
}
