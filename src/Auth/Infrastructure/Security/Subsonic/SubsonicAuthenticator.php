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
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\AppKeySecret;
use App\Auth\Domain\Model\SubsonicCredential;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\SubsonicCredentialRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Http\RateLimitSubject;
use Baander\RedisRateLimiter\Limiter\RefundableRateLimiterFactoryInterface;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;

/**
 * Subsonic protocol authentication and the app-specific password it checks.
 *
 * App keys come first and need no allowance, because nobody can guess one: an app that goes on
 * asking with a revoked key must not shut out the member's other apps or their sign-in to Bånder.
 * What is not a valid key then counts against the allowance of the secret it is tried on. The account
 * password shares the sign-in's allowance. Salted tokens, and passwords that resemble a key, are
 * never tried on the account password; they spend the allowance of the Subsonic password, and only
 * where the account has one they could be a guess at.
 */
final class SubsonicAuthenticator implements SubsonicAuthenticationInterface, SubsonicCredentialAdministrationInterface
{
    private ?string $dummyHash = null;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordHasherInterface $passwordHasher,
        private readonly SubsonicCredentialRepositoryInterface $credentials,
        private readonly SubsonicCredentialCipherInterface $cipher,
        private readonly AppKeyVerifier $appKeys,
        private readonly LoginFailureThrottleInterface $throttle,
        private readonly LoginFailureThrottleInterface $subsonicThrottle,
        private readonly RefundableRateLimiterFactoryInterface $clientFailures,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function authenticateKey(#[\SensitiveParameter] string $presented): ?SubsonicAccount
    {
        $secret = AppKeySecret::tryFrom($presented);
        $key = $secret === null ? null : $this->appKeys->matching($secret);
        $user = $key === null ? null : $this->users->findByUuid($key->userId);

        return $user === null ? null : $this->signIn($user, $key);
    }

    public function authenticatePassword(string $username, #[\SensitiveParameter] string $password, ?string $clientAddress): ?SubsonicAccount
    {
        $address = $password === '' ? null : $this->email($username);
        if ($address === null) {
            return null;
        }
        if (!AppKeySecret::resembles($password)) {
            return $this->authenticateAccountPassword($address, $password, $clientAddress);
        }

        $user = $this->users->findByEmail($address);
        $secret = AppKeySecret::tryFrom($password);
        $key = $secret === null ? null : $this->appKeys->matching($secret);
        if ($user !== null && $key !== null && $key->userId->equals($user->getId())) {
            return $this->signIn($user, $key);
        }

        $stored = $this->subsonicPasswordOf($user);
        if ($user === null || $stored === null || !AppKeySecret::resembles($stored)) {
            return $this->refuseKey();
        }

        return $this->authenticateSubsonicPassword($user, $address, hash_equals($stored, $password));
    }

    public function authenticateToken(string $username, string $salt, string $token): ?SubsonicAccount
    {
        $address = $salt === '' || preg_match('/\A[0-9a-fA-F]{32}\z/D', $token) !== 1 ? null : $this->email($username);
        if ($address === null) {
            return null;
        }

        $user = $this->users->findByEmail($address);
        $key = $this->appKeys->matchingToken(self::idOf($user), $salt, $token);
        if ($user !== null && $key !== null) {
            return $this->signIn($user, $key);
        }

        $stored = $this->subsonicPasswordOf($user);
        if ($user === null || $stored === null) {
            return $this->refuseKey();
        }

        return $this->authenticateSubsonicPassword($user, $address, AppKeyVerifier::isToken($token, $stored, $salt));
    }

    private function authenticateAccountPassword(Email $address, #[\SensitiveParameter] string $password, ?string $clientAddress): ?SubsonicAccount
    {
        $client = $this->clientFailures->create(RateLimitSubject::ofAddress($clientAddress));
        if (!$client->consume()->isAccepted()) {
            $this->logger->warning('Subsonic login failure limit of a client address exceeded.', ['ip' => $clientAddress]);

            return null;
        }
        if ($this->throttle->reserve($address) !== null) {
            $client->refund();
            $this->logger->warning('Subsonic login per-account failure limit exceeded.');

            return null;
        }

        try {
            $user = $this->userWithPassword($address, $password);
        } catch (\Throwable $notAFailedGuess) {
            $client->refund();
            $this->throttle->refund($address);

            throw $notAFailedGuess;
        }
        if ($user === null) {
            return null;
        }
        $client->refund();
        $this->throttle->refund($address);

        return $this->signIn($user);
    }

    private function userWithPassword(Email $address, #[\SensitiveParameter] string $password): ?User
    {
        $user = $this->users->findByEmail($address);
        if ($user === null) {
            $this->passwordHasher->verify($password, $this->dummyHash());
            $this->logger->debug('Subsonic password authentication failed: user not found.');

            return null;
        }

        $stored = $this->subsonicPasswordOf($user);
        if ($stored !== null && hash_equals($stored, $password)) {
            return $user;
        }
        $hash = $user->getPassword();
        if ($this->passwordHasher->verify($password, $hash ?? $this->dummyHash()) && $hash !== null) {
            return $user;
        }
        $this->logger->debug('Subsonic password authentication failed: invalid password.', ['user_id' => $user->getPublicId()->toString()]);

        return null;
    }

    private function authenticateSubsonicPassword(User $user, Email $address, bool $matches): ?SubsonicAccount
    {
        if ($this->subsonicThrottle->reserve($address) !== null) {
            $this->logger->warning('Subsonic app password per-account failure limit exceeded.');

            return null;
        }
        if (!$matches) {
            $this->logger->debug('Subsonic app password authentication failed.', ['user_id' => $user->getPublicId()->toString()]);

            return null;
        }
        $this->subsonicThrottle->refund($address);

        return $this->signIn($user);
    }

    private function refuseKey(): null
    {
        $this->logger->debug('Subsonic app key authentication failed.');

        return null;
    }

    private function signIn(User $user, ?AppKey $key = null): ?SubsonicAccount
    {
        if ($user->isAccessEndedAt(new DateTimeImmutable())) {
            $this->logger->debug('Subsonic authentication failed: account disabled or guest expired.', ['user_id' => $user->getPublicId()->toString()]);

            return null;
        }
        if ($key !== null) {
            $this->appKeys->recordUse($key);
        }

        return new SubsonicAccount($user->getId(), $user->getEmail() ?? '', $user->getName(), $user->getRoles());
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

    private function subsonicPasswordOf(?User $user): ?string
    {
        $credential = $this->credentials->findByUserId(self::idOf($user));

        return $credential === null ? null : $this->cipher->open($credential->getPasswordCiphertext());
    }

    /** An address without an account costs the same queries, so that the time of the answer does not name the accounts. */
    private static function idOf(?User $user): Uuid
    {
        return $user?->getId() ?? Uuid::generate();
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
        if ($user === null || $user->isBeingDeleted()) {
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

    private function dummyHash(): string
    {
        return $this->dummyHash ??= $this->passwordHasher->hash(random_bytes(16) |> bin2hex(...));
    }
}
