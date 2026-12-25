<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Infrastructure\Security;

use App\Auth\Application\DTO\SubsonicAccount;
use App\Auth\Application\Port\LoginFailureThrottleInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\AppKeySecret;
use App\Auth\Domain\Model\SubsonicCredential;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\SubsonicCredentialRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Security\Subsonic\AppKeyVerifier;
use App\Auth\Infrastructure\Security\Subsonic\SubsonicAuthenticator;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Baander\RedisRateLimiter\Limiter\RefundableLimiterInterface;
use Baander\RedisRateLimiter\Limiter\RefundableRateLimiterFactoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\RateLimit;

final class SubsonicAuthenticatorTest extends TestCase
{
    private User $user;

    /** @var array<string, SubsonicCredential> */
    private array $credentials = [];

    /** @var array<string, AppKey> by their hash */
    private array $keys = [];

    /** @var list<string> what each allowance was asked, as "allowance call subject" */
    private array $throttled = [];

    /** @var list<string> the allowances that are used up */
    private array $exhausted = [];

    /** @var list<string> the repository calls of the sign-ins */
    private array $queries = [];
    private bool $databaseIsDown = false;

    private MockClock $clock;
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
        $this->keys = [];
        $this->throttled = [];
        $this->exhausted = [];
        $this->queries = [];
        $this->databaseIsDown = false;
        $this->clock = new MockClock('2026-12-25 12:00:00');

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturnCallback(function (Email $email): ?User {
            $this->queries[] = 'user';

            return match (true) {
                $this->databaseIsDown => throw new \RuntimeException('The database is down.'),
                $email->toString() === 'admin@baander.app' => $this->user,
                default => null,
            };
        });
        $users->method('findByUuid')->willReturnCallback(
            fn (Uuid $id): ?User => $id->equals($this->user->getId()) ? $this->user : null,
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
        $credentials->method('findByUserId')->willReturnCallback(function (Uuid $userId): ?SubsonicCredential {
            $this->queries[] = 'Subsonic password';

            return $this->credentials[$userId->toString()] ?? null;
        });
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

        $keys = $this->createStub(AppKeyRepositoryInterface::class);
        $keys->method('findByHash')->willReturnCallback(fn (string $hash): ?AppKey => $this->keys[$hash] ?? null);
        $keys->method('forUser')->willReturnCallback(function (Uuid $userId): array {
            $this->queries[] = 'keys';

            return array_values(array_filter($this->keys, static fn (AppKey $key): bool => $key->userId->equals($userId)));
        });
        $keys->method('recordUse')->willReturnCallback(function (Uuid $id, \DateTimeImmutable $at): void {
            foreach ($this->keys as $hash => $key) {
                if ($key->id->equals($id)) {
                    $this->keys[$hash] = new AppKey($key->id, $key->publicId, $key->userId, $key->name, $key->hash, $key->ciphertext, $key->createdAt, $at);
                }
            }
        });

        $this->authenticator = new SubsonicAuthenticator(
            $users,
            $hasher,
            $credentials,
            $cipher,
            new AppKeyVerifier($keys, $cipher, $this->clock),
            $this->throttle('login'),
            $this->throttle('subsonic'),
            $this->clientFailures(),
            new NullLogger(),
        );
    }

    public function testAccountPasswordAndSubsonicTokenAuthenticateTheSameEnabledAccount(): void
    {
        $plain = $this->passwordSignIn('admin@baander.app', 'Account-password-1');
        self::assertNotNull($plain);
        self::assertSame('admin@baander.app', $plain->email);
        self::assertSame(['ROLE_SUPER_ADMIN'], $plain->roles);

        self::assertNull($this->passwordSignIn('admin@baander.app', 'wrong-password'));
        $accountToken = md5('Account-password-1salt');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'salt', $accountToken));

        $this->authenticator->setPassword('admin@baander.app', 'Subsonic-password-1');
        $token = md5('Subsonic-password-1' . 'abc123');
        $account = $this->authenticator->authenticateToken('admin@baander.app', 'abc123', strtoupper($token));
        self::assertNotNull($account);
        self::assertSame($this->user->getId()->toString(), $account->userId->toString());
        self::assertNotNull($this->passwordSignIn('admin@baander.app', 'Subsonic-password-1'));
        $wrongToken = md5('wrongabc123');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'abc123', $wrongToken));
    }

    public function testDisabledAccountsAndExpiredCredentialsFailWithoutChargingTheFailureLimit(): void
    {
        $this->authenticator->setPassword('admin@baander.app', 'Subsonic-password-1');
        $this->user->disable();

        self::assertNull($this->passwordSignIn('admin@baander.app', 'Account-password-1'));
        $token = md5('Subsonic-password-1salt');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'salt', $token));
        self::assertSame([
            'client reserve 198.18.10.1',
            'login reserve admin@baander.app',
            'client refund 198.18.10.1',
            'login refund admin@baander.app',
            'subsonic reserve admin@baander.app',
            'subsonic refund admin@baander.app',
        ], $this->throttled);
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

    public function testAnAppKeySignsInInEachModeWithoutSpendingAnAllowance(): void
    {
        $this->exhausted = ['client', 'login', 'subsonic'];
        $key = $this->key();
        $this->key();

        foreach ([
            'API key' => $this->authenticator->authenticateKey($key),
            'password' => $this->passwordSignIn('Admin@baander.app', $key),
            'token' => $this->authenticator->authenticateToken('admin@baander.app', 'abc123', md5($key . 'abc123')),
        ] as $mode => $account) {
            self::assertSame($this->user->getId()->toString(), $account?->userId->toString(), $mode);
        }
        self::assertSame([], $this->throttled);
    }

    public function testARevokedKeySpendsNoAllowanceOfAnAccountWithoutASubsonicPassword(): void
    {
        $this->assertRefusesInEachMode($this->revokedKey());

        self::assertSame([], $this->throttled);
    }

    public function testARevokedKeySpendsTheAllowanceOfASubsonicPasswordItCouldBeAGuessAt(): void
    {
        $key = $this->revokedKey();
        $this->authenticator->setPassword('admin@baander.app', 'Subsonic-password-1');
        $this->assertRefusesInEachMode($key);
        self::assertSame(['subsonic reserve admin@baander.app'], $this->throttled, 'The token alone hides what was sent.');

        $this->throttled = [];
        $this->authenticator->setPassword('admin@baander.app', AppKeySecret::generate()->toString());
        $this->assertRefusesInEachMode($key);
        self::assertSame(['subsonic reserve admin@baander.app', 'subsonic reserve admin@baander.app'], $this->throttled);

        $this->exhausted = ['subsonic'];
        self::assertNotNull($this->passwordSignIn('admin@baander.app', 'Account-password-1'));
    }

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function typingMistakes(): iterable
    {
        yield 'a capital, which a phone puts first' => [ucfirst(...)];
        yield 'all capitals' => [strtoupper(...)];
        yield 'a blank at the end' => [static fn (string $key): string => $key . ' '];
        yield 'blanks between the groups' => [static fn (string $key): string => str_replace('-', ' ', $key)];
        yield 'a character left out' => [static fn (string $key): string => substr($key, 1)];
        yield 'the letter o' => [static fn (string $key): string => 'o' . substr($key, 1)];
    }

    /** @param \Closure(string): string $mistype */
    #[DataProvider('typingMistakes')]
    public function testAMistypedKeyIsRefusedWithoutSpendingTheAllowanceOfTheAccountsSignIn(\Closure $mistype): void
    {
        $key = 'a' . substr(AppKeySecret::generate()->toString(), 1);
        $this->store($key);

        $mistyped = $mistype($key);
        self::assertNull($this->passwordSignIn('admin@baander.app', $mistyped));
        self::assertNotNull($this->passwordSignIn('admin@baander.app', $key));
        self::assertSame([], $this->throttled);
    }

    public function testRefusedAccountPasswordsAreLimitedPerClientAddress(): void
    {
        self::assertNull($this->passwordSignIn('missing@baander.app', 'guess-1'));
        self::assertSame(['client reserve 198.18.10.1', 'login reserve missing@baander.app'], $this->throttled);

        $this->throttled = [];
        $this->exhausted = ['client'];
        self::assertNull($this->passwordSignIn('admin@baander.app', 'Account-password-1'));
        self::assertSame(['client reserve 198.18.10.1'], $this->throttled);
    }

    public function testAnAccountThatWaitsDoesNotUseUpTheAllowanceOfTheClientAddress(): void
    {
        $this->exhausted = ['login'];

        self::assertNull($this->passwordSignIn('admin@baander.app', 'Account-password-1'));
        self::assertSame(['client reserve 198.18.10.1', 'login reserve admin@baander.app', 'client refund 198.18.10.1'], $this->throttled);
    }

    public function testAFailingDatabaseSpendsNoAllowance(): void
    {
        $this->databaseIsDown = true;
        $error = null;
        try {
            $this->passwordSignIn('admin@baander.app', 'Account-password-1');
        } catch (\RuntimeException $error) {
        }

        self::assertSame('The database is down.', $error?->getMessage());
        self::assertSame([
            'client reserve 198.18.10.1',
            'login reserve admin@baander.app',
            'client refund 198.18.10.1',
            'login refund admin@baander.app',
        ], $this->throttled);
    }

    public function testAnUnknownAddressCostsTheQueriesOfAKnownOne(): void
    {
        $token = md5('anything');
        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'abc123', $token));
        $known = $this->queries;
        $this->queries = [];
        self::assertNull($this->authenticator->authenticateToken('missing@baander.app', 'abc123', $token));

        self::assertSame(['user', 'keys', 'Subsonic password'], $known);
        self::assertSame($known, $this->queries);
    }

    public function testTheSubsonicPasswordWaitsWhileItsAllowanceIsUsedUp(): void
    {
        $this->authenticator->setPassword('admin@baander.app', 'Subsonic-password-1');
        $token = md5('Subsonic-password-1abc123');
        $this->exhausted = ['subsonic'];

        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'abc123', $token));
        $this->exhausted = [];
        self::assertNotNull($this->authenticator->authenticateToken('admin@baander.app', 'abc123', $token));
    }

    public function testAnAccountPasswordInTheFormOfAKeyIsNotTried(): void
    {
        $password = AppKeySecret::generate()->toString();
        $this->user->changePassword('hashed:' . $password);

        self::assertNull($this->passwordSignIn('admin@baander.app', $password));
        $this->authenticator->setPassword('admin@baander.app', $password);
        self::assertNotNull($this->passwordSignIn('admin@baander.app', $password));
    }

    public function testAKeyWorksOnlyForItsOwner(): void
    {
        $key = $this->key(new Uuid());

        $this->assertRefusesInEachMode($key);
        self::assertNull($this->passwordSignIn('missing@baander.app', $this->key()));
    }

    public function testAKeyThatNoLongerOpensCountsInNoMode(): void
    {
        $key = $this->key(ciphertext: '');

        $this->assertRefusesInEachMode($key);
    }

    public function testAKeyOfADisabledAccountIsRefusedAndNotRecordedAsUsed(): void
    {
        $key = $this->key();
        $this->user->disable();

        self::assertNull($this->authenticator->authenticateKey($key));
        self::assertNull($this->lastUse($key));
    }

    public function testTheLastUseIsWrittenAtMostOnceAnHour(): void
    {
        $key = $this->key();
        $uses = [];
        foreach (['+0 minutes', '+59 minutes', '+2 minutes'] as $later) {
            $this->clock->modify($later);
            self::assertNotNull($this->authenticator->authenticateKey($key));
            $uses[] = $this->lastUse($key);
        }

        self::assertSame(['12:00', '12:00', '13:01'], $uses);
    }

    private function key(?Uuid $owner = null, ?string $ciphertext = null): string
    {
        $key = AppKeySecret::generate()->toString();
        $this->store($key, $owner, $ciphertext);

        return $key;
    }

    private function store(string $key, ?Uuid $owner = null, ?string $ciphertext = null): void
    {
        $hash = hash('sha256', $key);
        $this->keys[$hash] = AppKey::create(
            $owner ?? $this->user->getId(),
            'Phone',
            $hash,
            $ciphertext ?? base64_encode($key),
            $this->clock->now(),
        );
    }

    private function revokedKey(): string
    {
        $key = $this->key();
        $this->keys = [];

        return $key;
    }

    private function passwordSignIn(string $username, string $password): ?SubsonicAccount
    {
        return $this->authenticator->authenticatePassword($username, $password, '198.18.10.1');
    }

    private function assertRefusesInEachMode(string $key): void
    {
        self::assertNull($this->authenticator->authenticateKey($key));
        self::assertNull($this->passwordSignIn('admin@baander.app', $key));
        $this->assertRefusesTokenOf($key);
    }

    private function assertRefusesTokenOf(string $key): void
    {
        $token = md5($key . 'abc123');

        self::assertNull($this->authenticator->authenticateToken('admin@baander.app', 'abc123', $token));
    }

    private function lastUse(string $key): ?string
    {
        return $this->keys[hash('sha256', $key)]->lastUsedAt?->format('H:i');
    }

    private function throttle(string $name): LoginFailureThrottleInterface
    {
        $throttle = $this->createStub(LoginFailureThrottleInterface::class);
        $throttle->method('reserve')->willReturnCallback(function (Email $email) use ($name): ?int {
            $this->throttled[] = "{$name} reserve {$email->toString()}";

            return in_array($name, $this->exhausted, true) ? 60 : null;
        });
        $throttle->method('refund')->willReturnCallback(function (Email $email) use ($name): void {
            $this->throttled[] = "{$name} refund {$email->toString()}";
        });

        return $throttle;
    }

    private function clientFailures(): RefundableRateLimiterFactoryInterface
    {
        $factory = $this->createStub(RefundableRateLimiterFactoryInterface::class);
        $factory->method('create')->willReturnCallback(function (?string $client): RefundableLimiterInterface {
            $limiter = $this->createStub(RefundableLimiterInterface::class);
            $limiter->method('consume')->willReturnCallback(function () use ($client): RateLimit {
                $this->throttled[] = "client reserve {$client}";

                return new RateLimit(0, $this->clock->now(), !in_array('client', $this->exhausted, true), 50);
            });
            $limiter->method('refund')->willReturnCallback(function () use ($client): void {
                $this->throttled[] = "client refund {$client}";
            });

            return $limiter;
        });

        return $factory;
    }
}
