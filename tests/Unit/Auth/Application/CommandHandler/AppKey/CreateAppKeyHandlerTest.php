<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler\AppKey;

use App\Auth\Application\Command\AppKey\CreateAppKeyCommand;
use App\Auth\Application\CommandHandler\AppKey\CreateAppKeyHandler;
use App\Auth\Application\DTO\CreatedAppKey;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\Exception\AppKeyLimitReachedException;
use App\Auth\Application\Exception\CredentialsChangedException;
use App\Auth\Application\Exception\EmailUnverifiedException;
use App\Auth\Application\Exception\StepUpFailedException;
use App\Auth\Application\Port\PasskeyVerifierInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\StepUpAttemptThrottleInterface;
use App\Auth\Application\Port\SubsonicCredentialCipherInterface;
use App\Auth\Application\Port\TotpVerifierInterface;
use App\Auth\Application\Service\StepUpVerifier;
use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class CreateAppKeyHandlerTest extends TestCase
{
    private User $user;
    private int $stepUpAttempts = 0;
    private int $lockedEpoch = 0;
    private int $existing = 0;

    /** @var list<AppKey> */
    private array $added = [];

    /** @var list<string> */
    private array $steps = [];

    protected function setUp(): void
    {
        $this->user = User::register(new Email('listener@baander.app'), 'hashed', 'Listener');
        $this->user->verifyEmail();
        $this->lockedEpoch = $this->user->getCredentialEpoch();
    }

    public function testTheKeyIsStoredAsItsHashAndItsSealedCopy(): void
    {
        $created = $this->create();

        self::assertCount(1, $this->added);
        $key = $this->added[0];
        self::assertSame([$created->key, 'Phone'], [$key, $key->name]);
        self::assertTrue($this->user->getId()->equals($key->userId));
        self::assertSame($created->secret->hash(), $key->hash);
        self::assertSame('sealed:' . $created->secret->toString(), $key->ciphertext);
        self::assertSame('2026-12-25 12:00:00', $key->createdAt->format('Y-m-d H:i:s'));
        self::assertNull($key->lastUsedAt);
        self::assertSame(
            ['transaction begins', 'user locked', 'keys counted', 'key added', 'transaction ends'],
            $this->steps,
            'Two keys made at once must not both count as the twentieth.',
        );
    }

    public function testAnUnverifiedAddressIsRefusedBeforeStepUpSpendsAnAttempt(): void
    {
        $this->user = User::register(new Email('unverified@baander.app'), 'hashed', 'Listener');

        $this->assertRefused(EmailUnverifiedException::class);
        self::assertSame(0, $this->stepUpAttempts);
    }

    public function testAWrongPasswordMakesNoKey(): void
    {
        $this->assertRefused(StepUpFailedException::class, 'not-the-password');
    }

    public function testACredentialChangeAfterStepUpMakesNoKey(): void
    {
        ++$this->lockedEpoch;

        $this->assertRefused(CredentialsChangedException::class);
    }

    public function testAMemberHasAtMostTwentyKeys(): void
    {
        $this->existing = 19;
        $this->create();
        self::assertCount(1, $this->added);

        $this->added = [];
        $this->existing = 20;
        $this->assertRefused(AppKeyLimitReachedException::class);
    }

    /** @param class-string<\Throwable> $exception */
    private function assertRefused(string $exception, string $password = 'current-password'): void
    {
        try {
            $this->create($password);
        } catch (\Throwable $error) {
            self::assertInstanceOf($exception, $error);
            self::assertSame([], $this->added);

            return;
        }
        self::fail('A key was made.');
    }

    private function create(string $password = 'current-password'): CreatedAppKey
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByUuid')->willReturn($this->user);
        $users->method('lockCredentialEpoch')->willReturnCallback(function (): int {
            $this->steps[] = 'user locked';

            return $this->lockedEpoch;
        });

        $keys = $this->createStub(AppKeyRepositoryInterface::class);
        $keys->method('countForUser')->willReturnCallback(function (): int {
            $this->steps[] = 'keys counted';

            return $this->existing;
        });
        $keys->method('add')->willReturnCallback(function (AppKey $key): void {
            $this->steps[] = 'key added';
            $this->added[] = $key;
        });

        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('verify')->willReturnCallback(static fn (string $plain): bool => $plain === 'current-password');
        $throttle = $this->createStub(StepUpAttemptThrottleInterface::class);
        $throttle->method('acquire')->willReturnCallback(function (): void {
            ++$this->stepUpAttempts;
        });
        $stepUp = new StepUpVerifier(
            $throttle,
            $hasher,
            $this->createStub(TotpVerifierInterface::class),
            $this->createStub(PasskeyRepositoryInterface::class),
            $this->createStub(PasskeyVerifierInterface::class),
            new NullLogger(),
        );

        $cipher = $this->createStub(SubsonicCredentialCipherInterface::class);
        $cipher->method('seal')->willReturnCallback(static fn (string $key): string => 'sealed:' . $key);
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (\Closure $work): mixed {
            $this->steps[] = 'transaction begins';
            $result = $work();
            $this->steps[] = 'transaction ends';

            return $result;
        });

        return new CreateAppKeyHandler($users, $keys, $stepUp, $cipher, $transaction, new MockClock('2026-12-25 12:00:00'))(
            new CreateAppKeyCommand($this->user->getId(), 'Phone', new PasswordStepUp($password)),
        );
    }
}
