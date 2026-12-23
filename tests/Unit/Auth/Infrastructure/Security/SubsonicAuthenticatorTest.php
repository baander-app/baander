<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security;

use App\Auth\Application\Port\LoginFailureThrottleInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Domain\Model\SubsonicCredential;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\SubsonicCredentialRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Security\Subsonic\SubsonicAuthenticator;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SubsonicAuthenticatorTest extends TestCase
{
    private User $user;

    /** @var array<string, SubsonicCredential> */
    private array $credentials = [];

    /** @var list<string> */
    private array $refunded = [];

    private SubsonicAuthenticator $authenticator;

    protected function setUp(): void
    {
        $this->user = User::createByOperator(
            new Email('admin@baander.app'),
            'hashed:Account-password-1',
            'Admin',
            ['ROLE_SUPER_ADMIN'],
        );
        $this->credentials = [];
        $this->refunded = [];

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturnCallback(
            fn (Email $email): ?User => $email->toString() === 'admin@baander.app' ? $this->user : null,
        );
        $users->method('findByPublicId')->willReturnCallback(
            fn (PublicId $id): ?User => $id->toString() === $this->user->getPublicId()->toString() ? $this->user : null,
        );

        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('hash')->willReturnCallback(static fn (string $password): string => 'hashed:' . $password);
        $hasher->method('verify')->willReturnCallback(
            static fn (string $password, string $hash): bool => $hash === 'hashed:' . $password,
        );
        $hasher->method('needsRehash')->willReturn(false);

        $credentials = $this->createStub(SubsonicCredentialRepositoryInterface::class);
        $credentials->method('findByUserId')->willReturnCallback(
            fn (Uuid $userId): ?SubsonicCredential => $this->credentials[$userId->toString()] ?? null,
        );
        $credentials->method('save')->willReturnCallback(function (SubsonicCredential $credential): void {
            $this->credentials[$credential->getUserId()->toString()] = $credential;
        });
        $credentials->method('deleteByUserId')->willReturnCallback(function (Uuid $userId): bool {
            $key = $userId->toString();
            if (!isset($this->credentials[$key])) {
                return false;
            }
            unset($this->credentials[$key]);

            return true;
        });

        $cipher = $this->createStub(SubsonicCredentialCipherInterface::class);
        $cipher->method('seal')->willReturnCallback(static fn (string $password): string => base64_encode($password));
        $cipher->method('open')->willReturnCallback(static fn (string $ciphertext): ?string => base64_decode($ciphertext, true) ?: null);

        $throttle = $this->createStub(LoginFailureThrottleInterface::class);
        $throttle->method('reserve')->willReturn(null);
        $throttle->method('refund')->willReturnCallback(function (Email $email): void {
            $this->refunded[] = $email->toString();
        });

        $this->authenticator = new SubsonicAuthenticator($users, $hasher, $credentials, $cipher, $throttle, new NullLogger());
    }

    public function testAccountPasswordAndSubsonicTokenAuthenticateTheSameEnabledAccount(): void
    {
        $plain = $this->authenticator->authenticatePassword('admin@baander.app', 'Account-password-1');
        self::assertNotNull($plain);
        self::assertSame('admin@baander.app', $plain->email);
        self::assertSame(['ROLE_SUPER_ADMIN'], $plain->roles);

        self::assertNull($this->authenticator->authenticatePassword('admin@baander.app', 'wrong-password'));
        $accountToken = md5('Account-password-1salt');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'salt', $accountToken));

        $this->authenticator->setPassword('admin@baander.app', 'Subsonic-password-1');
        $token = md5('Subsonic-password-1' . 'abc123');
        $account = $this->authenticator->authenticateToken('admin@baander.app', 'abc123', strtoupper($token));
        self::assertNotNull($account);
        self::assertSame($this->user->getId()->toString(), $account->userId->toString());
        self::assertNotNull($this->authenticator->authenticatePassword('admin@baander.app', 'Subsonic-password-1'));
        $wrongToken = md5('wrongabc123');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'abc123', $wrongToken));
    }

    public function testDisabledAccountsAndExpiredCredentialsFailWithoutChargingTheFailureLimit(): void
    {
        $this->authenticator->setPassword('admin@baander.app', 'Subsonic-password-1');
        $this->user->disable();

        self::assertNull($this->authenticator->authenticatePassword('admin@baander.app', 'Account-password-1'));
        $token = md5('Subsonic-password-1salt');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'salt', $token));
        self::assertSame(['admin@baander.app', 'admin@baander.app'], $this->refunded);
    }

    public function testSettingAndClearingUsesTheAccountIdentifierAndAppliesThePasswordPolicy(): void
    {
        $result = $this->authenticator->setPassword($this->user->getPublicId()->toString(), 'Subsonic-password-1');
        self::assertSame($this->user->getId()->toString(), $result['userId']->toString());
        $cleared = $this->authenticator->clearPassword('admin@baander.app');
        self::assertTrue($cleared['removed']);
        self::assertFalse($this->authenticator->clearPassword('admin@baander.app')['removed']);

        try {
            $this->authenticator->setPassword('admin@baander.app', 'short');
            self::fail('Accepted a short Subsonic password.');
        } catch (InvalidInputException $error) {
            self::assertStringContainsString('8', $error->getMessage());
        }

        $this->expectException(NotFoundException::class);
        $this->authenticator->setPassword('missing@baander.app', 'Subsonic-password-1');
    }
}
