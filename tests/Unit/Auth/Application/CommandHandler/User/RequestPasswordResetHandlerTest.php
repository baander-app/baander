<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler;

use App\Auth\Application\Command\User\RequestPasswordResetCommand;
use App\Auth\Application\CommandHandler\User\RequestPasswordResetHandler;
use App\Auth\Application\Port\PasswordResetDeliveryInterface;
use App\Auth\Application\Port\PasswordResetRequestThrottleInterface;
use App\Auth\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Auth\Application\Service\ResponseFloor;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\AccountDeletions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class RequestPasswordResetHandlerTest extends TestCase
{
    private UserRepositoryInterface&Stub $userRepository;
    private PasswordResetTokenRepositoryInterface&MockObject $tokenRepository;
    private bool $throttleAccepts = true;
    /** @var list<string> */
    private array $throttledEmails = [];
    /** @var list<array{User, string, \DateTimeImmutable}> */
    private array $delivered = [];
    private RequestPasswordResetHandler $handler;
    private bool $active = false;
    /** The user as read under the row lock, when a change committed while the lock waited; otherwise the user findByEmail() returned */
    private ?User $locked = null;
    private bool $lockedSet = false;
    private MockClock $clock;

    /** @var list<string> the addresses for which an email was prepared and not sent */
    private array $rehearsed = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-24 12:00:00');
        $this->userRepository = $this->createStub(UserRepositoryInterface::class);
        $this->userRepository->method('lockAndFind')->willReturnCallback(function (): ?User {
            self::assertTrue($this->active, 'The lock is taken inside the transaction.');

            return $this->lockedSet ? $this->locked : $this->userRepository->findByEmail(new Email('test@baander.app'));
        });
        $this->tokenRepository = $this->createMock(PasswordResetTokenRepositoryInterface::class);
        $this->handler = $this->handler(60);
    }

    public function testChargesTheNormalizedAddressBeforeIssuingAToken(): void
    {
        $this->userRepository->method('findByEmail')->willReturn($this->user());
        $this->tokenRepository->expects($this->once())->method('issue');

        ($this->handler)(new RequestPasswordResetCommand(new Email('Test@Baander.app')));

        self::assertSame(['test@baander.app'], $this->throttledEmails);
    }

    public function testChargesUnknownAddressesToo(): void
    {
        $this->userRepository->method('findByEmail')->willReturn(null);
        $this->tokenRepository->expects($this->never())->method('issue');

        ($this->handler)(new RequestPasswordResetCommand(new Email('unknown@baander.app')));

        self::assertSame(['unknown@baander.app'], $this->throttledEmails);
        self::assertSame([], $this->delivered);
        self::assertSame(['unknown@baander.app'], $this->rehearsed, 'The work of an email does not tell the two apart.');
    }

    public function testIssuesNoTokenWhenTheAccountLimitIsReached(): void
    {
        $this->throttleAccepts = false;
        $this->userRepository->method('findByEmail')->willReturn($this->user());
        $this->tokenRepository->expects($this->never())->method('issue');

        ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));

        self::assertSame([], $this->delivered);
    }

    public function testIssuesARandomTokenToTheUserForTheConfiguredLifetime(): void
    {
        $user = $this->user();
        $this->userRepository->method('findByEmail')->willReturn($user);
        $issued = [];
        $this->tokenRepository->expects($this->exactly(2))->method('issue')
            ->willReturnCallback(static function (Uuid $userId, string $token, \DateTimeImmutable $expiresAt) use (&$issued): void {
                $issued[] = [$userId, $token, $expiresAt];
            });

        $before = new \DateTimeImmutable('+90 minutes');
        $handler = $this->handler(90);
        $handler(new RequestPasswordResetCommand(new Email('test@baander.app')));
        $handler(new RequestPasswordResetCommand(new Email('test@baander.app')));
        $after = new \DateTimeImmutable('+90 minutes');

        [[$userId, $token, $expiresAt], [, $secondToken]] = $issued;
        self::assertTrue($user->getId()->equals($userId), 'The token belongs to the account, not the address.');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token, 'A token carries 256 random bits.');
        self::assertNotSame($token, $secondToken);
        self::assertGreaterThanOrEqual($before->getTimestamp(), $expiresAt->getTimestamp());
        self::assertLessThanOrEqual($after->getTimestamp(), $expiresAt->getTimestamp());

        self::assertCount(2, $this->delivered, 'Every issued token is delivered.');
        self::assertSame([], $this->rehearsed);
        [[$deliveredTo, $deliveredToken, $deliveredExpiry], [, $secondDelivered]] = $this->delivered;
        self::assertSame($user, $deliveredTo);
        self::assertSame($token, $deliveredToken, 'The delivered token is the one whose hash was stored.');
        self::assertSame($expiresAt, $deliveredExpiry);
        self::assertSame($secondToken, $secondDelivered);
    }

    /** An operator change that replaced the address while the lock waited leaves nothing to issue or send. */
    public function testIssuesNothingWhenTheLockedCopyNoLongerHasTheAddress(): void
    {
        $user = $this->user();
        $this->userRepository->method('findByEmail')->willReturn($user);
        $this->lockUnder(User::reconstitute(clone $user->getState()));
        $this->locked?->assignVerifiedEmail(new Email('replacement@baander.app'));
        $this->tokenRepository->expects($this->never())->method('issue');

        ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));

        self::assertSame([], $this->delivered);
    }

    public function testIssuesNothingForAnAccountThatIsBeingDeleted(): void
    {
        $user = $this->user();
        $this->userRepository->method('findByEmail')->willReturn($user);
        $this->lockUnder(AccountDeletions::begun($user));
        $this->tokenRepository->expects($this->never())->method('issue');

        ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));

        self::assertSame([], $this->delivered);
        self::assertSame(['test@baander.app'], $this->rehearsed);
    }

    public function testIssuesNothingForAUserDeletedWhileTheLockWaited(): void
    {
        $this->userRepository->method('findByEmail')->willReturn($this->user());
        $this->lockUnder(null);
        $this->tokenRepository->expects($this->never())->method('issue');

        ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));

        self::assertSame([], $this->delivered);
    }

    /** The token is stored inside the transaction and sent to the locked copy after the commit. */
    public function testIssuesUnderTheLockAndDeliversToTheLockedCopyAfterTheCommit(): void
    {
        $user = $this->user();
        $this->userRepository->method('findByEmail')->willReturn($user);
        $this->lockUnder(User::reconstitute(clone $user->getState()));
        $this->tokenRepository->expects($this->once())->method('issue')
            ->willReturnCallback(function (): void {
                self::assertTrue($this->active, 'The token is stored inside the transaction.');
            });

        ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));

        self::assertCount(1, $this->delivered);
        self::assertSame($this->locked, $this->delivered[0][0]);
    }

    /**
     * How long the work for an address takes on the test clock.
     *
     * @return iterable<string, array{bool, float}>
     */
    public static function outcomes(): iterable
    {
        yield 'an address with an account' => [true, 0.03];
        yield 'an address without one' => [false, 0.0];
    }

    #[DataProvider('outcomes')]
    public function testBothOutcomesAnswerTheFloorAfterTheLookup(bool $known, float $workSeconds): void
    {
        $this->userRepository->method('findByEmail')->willReturn($known ? $this->user() : null);
        $this->tokenRepository->expects($this->exactly($known ? 1 : 0))->method('issue')
            ->willReturnCallback(fn () => $this->clock->sleep($workSeconds));
        $before = $this->clock->now();

        ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));

        self::assertCount($known ? 1 : 0, $this->delivered);
        self::assertEqualsWithDelta(0.5, (float) $this->clock->now()->format('U.u') - (float) $before->format('U.u'), 0.000002);
    }

    /** A failure only an account can meet, such as a database error, answers after the floor too. */
    public function testAFailureStillAnswersTheFloorAfterTheLookup(): void
    {
        $this->userRepository->method('findByEmail')->willReturn($this->user());
        $this->tokenRepository->expects($this->once())->method('issue')->willThrowException(new \RuntimeException('The database is gone.'));
        $before = $this->clock->now();

        try {
            ($this->handler)(new RequestPasswordResetCommand(new Email('test@baander.app')));
            self::fail('The failure must reach the caller.');
        } catch (\RuntimeException $failure) {
            self::assertSame('The database is gone.', $failure->getMessage());
        }

        self::assertEqualsWithDelta(0.5, (float) $this->clock->now()->format('U.u') - (float) $before->format('U.u'), 0.000002);
    }

    public function testRejectsALifetimeShorterThanAMinute(): void
    {
        $this->tokenRepository->expects($this->never())->method('issue');
        $this->expectException(\InvalidArgumentException::class);

        $this->handler(0);
    }

    private function handler(int $lifetimeMinutes): RequestPasswordResetHandler
    {
        $throttle = $this->createStub(PasswordResetRequestThrottleInterface::class);
        $throttle->method('tryAcquire')->willReturnCallback(function (Email $email): bool {
            $this->throttledEmails[] = $email->toString();

            return $this->throttleAccepts;
        });

        $delivery = $this->createStub(PasswordResetDeliveryInterface::class);
        $delivery->method('deliver')->willReturnCallback(function (User $user, string $token, \DateTimeImmutable $expiresAt): void {
            self::assertFalse($this->active, 'The link is sent after the commit.');
            $this->delivered[] = [$user, $token, $expiresAt];
        });
        $delivery->method('rehearse')->willReturnCallback(function (Email $address): void {
            $this->rehearsed[] = $address->toString();
        });

        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(fn (float $seconds) => $this->clock->sleep($seconds));
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->active = true;
            try {
                return $operation();
            } finally {
                $this->active = false;
            }
        });

        return new RequestPasswordResetHandler($this->userRepository, $this->tokenRepository, $throttle, $delivery, $transaction, new ResponseFloor($this->clock, $sleeper, 500), $lifetimeMinutes);
    }

    private function lockUnder(?User $locked): void
    {
        $this->locked = $locked;
        $this->lockedSet = true;
    }

    private function user(): User
    {
        return User::register(new Email('test@baander.app'), 'hashed', 'Alice');
    }
}
