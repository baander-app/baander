<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\ChangeEmailCommand;
use App\Auth\Application\Command\User\ChangeOwnEmailCommand;
use App\Auth\Application\Command\User\ResendEmailVerificationCommand;
use App\Auth\Application\CommandHandler\User\ChangeEmailHandler;
use App\Auth\Application\CommandHandler\User\ChangeOwnEmailHandler;
use App\Auth\Application\CommandHandler\User\ResendEmailVerificationHandler;
use App\Auth\Application\DTO\IssuedEmailVerificationToken;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\Exception\EmailAddressInUseException;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Port\EmailChangeNoticeInterface;
use App\Auth\Application\Port\EmailVerificationDeliveryInterface;
use App\Auth\Application\Port\EmailVerificationResendThrottleInterface;
use App\Auth\Application\Port\EmailVerificationTokenRepositoryInterface;
use App\Auth\Application\Port\PasskeyVerifierInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\StepUpAttemptThrottleInterface;
use App\Auth\Application\Port\TotpVerifierInterface;
use App\Auth\Application\Service\EmailVerificationIssuer;
use App\Auth\Application\Service\StepUpVerifier;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Operator email changes take effect verified and tell the old address after the commit; resend
 * requests issue a token for the address that needs verifying and send it after the commit; the
 * user's own change holds the address as pending and sends its link after the commit. All act on
 * the user as read under its row lock.
 */
final class EmailVerificationHandlersTest extends TestCase
{
    private bool $active = false;
    /** @var array<string, User> by UUID */
    private array $users = [];
    /** @var array<string, User|null> by UUID: the user as read under the row lock, when a change committed while the lock waited */
    private array $locked = [];
    /** @var list<string> addresses taken by other accounts */
    private array $taken = [];
    /** @var list<array{string, bool}> saved email, inside the transaction */
    private array $saves = [];
    /** @var list<array{string, string}> email, token */
    private array $issued = [];
    /** @var list<array{string, string, bool}> recipient, token, inside the transaction */
    private array $delivered = [];
    /** @var list<User> the user each link was delivered for */
    private array $deliveredFor = [];
    private bool $throttleAllows = true;
    /** @var list<array{string, bool}> previous address, inside the transaction */
    private array $notices = [];

    public function testAnOperatorEmailChangeTakesEffectVerifiedAndTellsTheOldAddressAfterTheCommit(): void
    {
        $user = $this->user('alice@baander.app');
        $user->requestEmailChange(new Email('alice.pending@baander.app'));

        $changed = ($this->changeHandler())(new ChangeEmailCommand($user->getPublicId()->toString(), 'Alice.New@baander.app'));

        $this->assertSame($user, $changed);
        $this->assertSame('alice.new@baander.app', $user->getEmail());
        $this->assertTrue($user->isEmailVerified());
        $this->assertNull($user->getPendingEmail());
        $this->assertSame([['alice.new@baander.app', true]], $this->saves);
        $this->assertSame([], $this->issued, 'An operator change needs no verification link.');
        $this->assertSame([['alice@baander.app', false]], $this->notices);
    }

    public function testAnUnchangedAddressChangesAndSendsNothing(): void
    {
        $user = $this->user('alice@baander.app');

        ($this->changeHandler())(new ChangeEmailCommand($user->getPublicId()->toString(), 'ALICE@baander.app'));

        $this->assertSame([], $this->saves);
        $this->assertSame([], $this->notices);
    }

    /**
     * The copy read under the lock decides: an address another operator change set while the lock
     * waited is the previous address the notice goes to, and that copy is saved and returned.
     */
    public function testAnOperatorEmailChangeActsOnTheCopyReadUnderTheLock(): void
    {
        $user = $this->user('alice@baander.app');
        $locked = User::reconstitute(clone $user->getState());
        $locked->assignVerifiedEmail(new Email('alice.moved@baander.app'));
        $this->locked[$user->getId()->toString()] = $locked;

        $changed = ($this->changeHandler())(new ChangeEmailCommand($user->getPublicId()->toString(), 'alice.new@baander.app'));

        $this->assertSame($locked, $changed);
        $this->assertSame('alice.new@baander.app', $locked->getEmail());
        $this->assertSame('alice@baander.app', $user->getEmail());
        $this->assertSame([['alice.new@baander.app', true]], $this->saves);
        $this->assertSame([['alice.moved@baander.app', false]], $this->notices);
    }

    /** An operator change that already set the requested address while the lock waited leaves nothing to do. */
    public function testAnAddressSetWhileTheLockWaitedChangesAndSendsNothing(): void
    {
        $user = $this->user('alice@baander.app');
        $locked = User::reconstitute(clone $user->getState());
        $locked->assignVerifiedEmail(new Email('alice.new@baander.app'));
        $this->locked[$user->getId()->toString()] = $locked;

        $this->assertSame($locked, ($this->changeHandler())(new ChangeEmailCommand($user->getPublicId()->toString(), 'alice.new@baander.app')));

        $this->assertSame([], $this->saves);
        $this->assertSame([], $this->notices);
    }

    public function testAUserDeletedWhileTheLockWaitedIsReported(): void
    {
        $user = $this->user('alice@baander.app');
        $this->locked[$user->getId()->toString()] = null;

        $this->expectException(UserNotFoundException::class);

        try {
            ($this->changeHandler())(new ChangeEmailCommand($user->getPublicId()->toString(), 'alice.new@baander.app'));
        } finally {
            $this->assertSame([], $this->saves);
            $this->assertSame([], $this->notices);
        }
    }

    /**
     * Step-up checks the user as read before the transaction; the change is saved on, issued for
     * and sent to the copy read under the lock, here one whose address an operator changed while
     * the lock waited.
     */
    public function testAnOwnAddressChangeActsOnTheCopyReadUnderTheLock(): void
    {
        $user = $this->user('alice@baander.app');
        $locked = User::reconstitute(clone $user->getState());
        $locked->assignVerifiedEmail(new Email('alice.moved@baander.app'));
        $this->locked[$user->getId()->toString()] = $locked;

        ($this->changeOwnHandler())(new ChangeOwnEmailCommand($user->getId()->toString(), 'alice.new@baander.app', new PasswordStepUp('current-password')));

        $this->assertSame('alice.new@baander.app', $locked->getPendingEmail());
        $this->assertNull($user->getPendingEmail());
        $this->assertSame([['alice.moved@baander.app', true]], $this->saves);
        $this->assertCount(1, $this->issued);
        $this->assertSame('alice.new@baander.app', $this->issued[0][0]);
        $this->assertSame([['alice.new@baander.app', $this->issued[0][1], false]], $this->delivered);
        $this->assertSame([$locked], $this->deliveredFor);
    }

    public function testAnOwnAddressChangeOfAUserDeletedWhileTheLockWaitedIsReported(): void
    {
        $user = $this->user('alice@baander.app');
        $this->locked[$user->getId()->toString()] = null;

        $this->expectException(UserNotFoundException::class);

        try {
            ($this->changeOwnHandler())(new ChangeOwnEmailCommand($user->getId()->toString(), 'alice.new@baander.app', new PasswordStepUp('current-password')));
        } finally {
            $this->assertSame([], $this->saves);
            $this->assertSame([], $this->issued);
            $this->assertSame([], $this->delivered);
        }
    }

    public function testAnAddressInUseIsRejected(): void
    {
        $user = $this->user('alice@baander.app');
        $this->taken[] = 'bob@baander.app';

        $this->expectException(EmailAddressInUseException::class);

        try {
            ($this->changeHandler())(new ChangeEmailCommand($user->getPublicId()->toString(), 'bob@baander.app'));
        } finally {
            $this->assertSame('alice@baander.app', $user->getEmail());
            $this->assertSame([], $this->notices);
        }
    }

    public function testAnUnknownUserIsReported(): void
    {
        $this->expectException(UserNotFoundException::class);

        ($this->changeHandler())(new ChangeEmailCommand('nobody@baander.app', 'new@baander.app'));
    }

    public function testResendIssuesAndDeliversForAnUnverifiedUser(): void
    {
        $user = $this->user('alice@baander.app');

        ($this->resendHandler())(new ResendEmailVerificationCommand($user->getId()->toString()));

        $this->assertCount(1, $this->issued);
        $this->assertSame([['alice@baander.app', $this->issued[0][1], false]], $this->delivered);
    }

    public function testResendSendsANewLinkToAPendingAddressOfAVerifiedUser(): void
    {
        $user = User::createByOperator(new Email('bob@baander.app'), 'hashed', 'Bob', ['ROLE_USER']);
        $this->users[$user->getId()->toString()] = $user;
        $user->requestEmailChange(new Email('bob.new@baander.app'));

        ($this->resendHandler())(new ResendEmailVerificationCommand($user->getId()->toString()));

        $this->assertCount(1, $this->issued);
        $this->assertSame('bob.new@baander.app', $this->issued[0][0]);
        $this->assertSame([['bob.new@baander.app', $this->issued[0][1], false]], $this->delivered);
    }

    /** A resend that waited for an own address change sends its link for the address that change left pending. */
    public function testResendIssuesForTheCopyReadUnderTheLock(): void
    {
        $user = $this->user('alice@baander.app');
        $locked = User::reconstitute(clone $user->getState());
        $locked->requestEmailChange(new Email('alice.requested@baander.app'));
        $this->locked[$user->getId()->toString()] = $locked;

        ($this->resendHandler())(new ResendEmailVerificationCommand($user->getId()->toString()));

        $this->assertSame(['alice.requested@baander.app'], array_column($this->issued, 0));
        $this->assertSame([['alice.requested@baander.app', $this->issued[0][1], false]], $this->delivered);
    }

    public function testResendSendsNothingForAUserDeletedWhileTheLockWaited(): void
    {
        $user = $this->user('alice@baander.app');
        $this->locked[$user->getId()->toString()] = null;

        ($this->resendHandler())(new ResendEmailVerificationCommand($user->getId()->toString()));

        $this->assertSame([], $this->issued);
        $this->assertSame([], $this->delivered);
    }

    public function testResendSendsNothingOverTheLimitOrForAVerifiedAddress(): void
    {
        $unverified = $this->user('alice@baander.app');
        $verified = User::createByOperator(new Email('bob@baander.app'), 'hashed', 'Bob', ['ROLE_USER']);
        $this->users[$verified->getId()->toString()] = $verified;

        ($this->resendHandler())(new ResendEmailVerificationCommand($verified->getId()->toString()));
        $this->throttleAllows = false;
        ($this->resendHandler())(new ResendEmailVerificationCommand($unverified->getId()->toString()));
        ($this->resendHandler())(new ResendEmailVerificationCommand(Uuid::generate()->toString()));

        $this->assertSame([], $this->issued);
        $this->assertSame([], $this->delivered);
    }

    public function testTheIssuerSkipsDisabledAccountsAndRejectsAShortLifetime(): void
    {
        $user = $this->user('alice@baander.app');
        $user->disable();

        $this->assertNull($this->issuer()->issue($user));

        $this->expectException(\InvalidArgumentException::class);
        new EmailVerificationIssuer($this->createStub(EmailVerificationTokenRepositoryInterface::class), $this->createStub(EmailVerificationDeliveryInterface::class), 59);
    }

    /** A guest's access ends at its expiry, before the sweep disables the account. */
    public function testResendSendsNothingToAnExpiredGuestAndStillSendsToAnActiveOne(): void
    {
        $expired = User::createGuest('Expired guest', new \DateTimeImmutable('-1 second'));
        $active = User::createGuest('Active guest', new \DateTimeImmutable('+1 day'));
        foreach (['expired' => $expired, 'active' => $active] as $name => $guest) {
            $guest->requestEmailChange(new Email($name . '.guest@baander.app'));
            $this->users[$guest->getId()->toString()] = $guest;
        }

        ($this->resendHandler())(new ResendEmailVerificationCommand($expired->getId()->toString()));
        ($this->resendHandler())(new ResendEmailVerificationCommand($active->getId()->toString()));

        $this->assertSame(['active.guest@baander.app'], array_column($this->issued, 0));
        $this->assertSame(['active.guest@baander.app'], array_column($this->delivered, 0));
    }

    public function testAnIssuedTokenCannotBeSerialized(): void
    {
        $this->expectException(\LogicException::class);

        serialize(new IssuedEmailVerificationToken('raw', new \DateTimeImmutable(), new Email('alice@baander.app')));
    }

    private function user(string $email): User
    {
        $user = User::register(new Email($email), 'hashed', 'Alice');
        $this->users[$user->getId()->toString()] = $user;

        return $user;
    }

    private function changeHandler(): ChangeEmailHandler
    {
        $notice = $this->createStub(EmailChangeNoticeInterface::class);
        $notice->method('deliver')->willReturnCallback(function (User $user, Email $previous): void {
            $this->notices[] = [$previous->toString(), $this->active];
        });

        return new ChangeEmailHandler(new UserLookup($this->userRepository()), $this->userRepository(), $notice, $this->transaction());
    }

    private function changeOwnHandler(): ChangeOwnEmailHandler
    {
        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('verify')->willReturnCallback(static fn (string $plain): bool => $plain === 'current-password');
        $stepUp = new StepUpVerifier(
            $this->createStub(StepUpAttemptThrottleInterface::class),
            $hasher,
            $this->createStub(TotpVerifierInterface::class),
            $this->createStub(PasskeyRepositoryInterface::class),
            $this->createStub(PasskeyVerifierInterface::class),
            new NullLogger(),
        );

        return new ChangeOwnEmailHandler($this->userRepository(), $stepUp, $this->issuer(), $this->transaction());
    }

    private function resendHandler(): ResendEmailVerificationHandler
    {
        $throttle = $this->createStub(EmailVerificationResendThrottleInterface::class);
        $throttle->method('tryAcquire')->willReturnCallback(fn (): bool => $this->throttleAllows);

        return new ResendEmailVerificationHandler($this->userRepository(), $throttle, $this->issuer(), $this->transaction());
    }

    private function issuer(): EmailVerificationIssuer
    {
        $tokens = $this->createStub(EmailVerificationTokenRepositoryInterface::class);
        $tokens->method('issue')->willReturnCallback(function (Uuid $userId, Email $email, string $token): void {
            $this->assertTrue($this->active, 'The token is stored inside the transaction.');
            $this->issued[] = [$email->toString(), $token];
        });
        $delivery = $this->createStub(EmailVerificationDeliveryInterface::class);
        $delivery->method('deliver')->willReturnCallback(function (User $user, Email $address, string $token): void {
            $this->delivered[] = [$address->toString(), $token, $this->active];
            $this->deliveredFor[] = $user;
        });

        return new EmailVerificationIssuer($tokens, $delivery, 86400);
    }

    private function userRepository(): UserRepositoryInterface
    {
        $repository = $this->createStub(UserRepositoryInterface::class);
        $repository->method('findByPublicId')->willReturnCallback(function (PublicId $id): ?User {
            foreach ($this->users as $user) {
                if ($id->equals($user->getPublicId())) { return $user; }
            }
            return null;
        });
        $repository->method('findByUuid')->willReturnCallback(fn (Uuid $id): ?User => $this->users[$id->toString()] ?? null);
        $repository->method('lockAndFind')->willReturnCallback(function (Uuid $id): ?User {
            $this->assertTrue($this->active, 'The lock is taken inside the transaction.');

            return array_key_exists($id->toString(), $this->locked) ? $this->locked[$id->toString()] : $this->users[$id->toString()] ?? null;
        });
        $repository->method('findByEmail')->willReturnCallback(function (Email $email): ?User {
            foreach ($this->users as $user) {
                if ($user->getEmail() === $email->toString()) {
                    return $user;
                }
            }

            return null;
        });
        $repository->method('existsWithEmail')->willReturnCallback(fn (Email $email): bool => in_array($email->toString(), $this->taken, true));
        $repository->method('save')->willReturnCallback(function (User $user): void {
            $this->saves[] = [$user->getEmail(), $this->active];
        });

        return $repository;
    }

    private function transaction(): TransactionPortInterface
    {
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->active = true;
            try {
                return $operation();
            } finally {
                $this->active = false;
            }
        });

        return $transaction;
    }
}
