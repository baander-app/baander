<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler;

use App\Auth\Application\Command\Passkey\DeletePasskeyCommand;
use App\Auth\Application\CommandHandler\Passkey\DeletePasskeyHandler;
use App\Auth\Application\DTO\PasskeyStepUp;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\Exception\LastSignInMethodException;
use App\Auth\Application\Exception\StepUpFailedException;
use App\Auth\Application\Port\PasskeyVerifierInterface;
use App\Auth\Application\Port\PasswordHasherInterface;
use App\Auth\Application\Port\StepUpAttemptThrottleInterface;
use App\Auth\Application\Port\TotpVerifierInterface;
use App\Auth\Application\Service\StepUpVerifier;
use App\Auth\Domain\Event\Passkey\PasskeyDeleted;
use App\Auth\Domain\Model\Passkey\Passkey;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\Passkey\PasskeyRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Uid\Uuid as SymfonyUuid;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Removing one's own passkey needs the current password, plus a current code when TOTP is on.
 * It records PasskeyDeleted, keeps the requesting session, ends the others and closes their
 * connections once it has committed.
 */
final class DeletePasskeyHandlerTest extends TestCase
{
    use RecordsCredentialChanges;

    private User $user;
    private Passkey $laptop;
    private Passkey $phone;
    /** @var list<string> the passkeys removed and the events recorded, each marked when it ran inside the transaction */
    private array $writes = [];
    /** @var list<Passkey> the user's passkeys as storage answers them outside the transaction */
    private array $stored = [];
    /** @var list<Passkey>|null the user's passkeys as storage answers them under the account's row lock; null for $stored */
    private ?array $storedUnderLock = null;

    protected function setUp(): void
    {
        $this->user = User::register(new Email('test@baander.app'), 'hashed', 'Alice');
        $this->laptop = Passkey::create(Uuid::v7(), 'Laptop', 'laptop-credential', [], 0);
        $this->phone = Passkey::create(Uuid::v7(), 'Phone', 'phone-credential', [], 0);
        $this->stored = [$this->laptop, $this->phone];
    }

    public function testStepUpRemovesThePasskeyRecordsItAndEndsEveryOtherSession(): void
    {
        $this->user->enableTotp('sealed-secret');
        $session = $this->signedInSession($this->user);

        $kept = $this->handler()(new DeletePasskeyCommand(
            $this->user->getId()->toString(),
            $this->laptop->getPublicId()->toString(),
            new PasswordStepUp('current-password', '123456'),
            $session,
        ));

        self::assertSame(['phone-credential'], $kept);
        self::assertSame([
            'remove Laptop in transaction',
            'event ' . $this->laptop->getId()->toString() . ' in transaction',
        ], $this->writes);
        self::assertSame([
            'end sessions keeping ' . $session,
            'commit',
            'close other-session-token',
        ], $this->credentialChanges);
    }

    public function testWithTotpOnThePasswordAloneRemovesNothing(): void
    {
        $this->user->enableTotp('sealed-secret');

        try {
            $this->handler()(new DeletePasskeyCommand($this->user->getId()->toString(), $this->laptop->getPublicId()->toString(), new PasswordStepUp('current-password')));
            self::fail('A missing code must be refused.');
        } catch (StepUpFailedException) {
        }

        self::assertSame([], $this->writes);
        self::assertSame([], $this->credentialChanges);
    }

    public function testAPasskeyTheUserDoesNotHaveIsNotFoundBeforeAnyStepUpAttempt(): void
    {
        try {
            $this->handler()(new DeletePasskeyCommand($this->user->getId()->toString(), (new PublicId())->toString(), new PasswordStepUp('current-password')));
            self::fail('An unknown passkey must be reported.');
        } catch (NotFoundException) {
        }

        self::assertSame(0, $this->stepUpAttempts);
        self::assertSame([], $this->writes);
    }

    public function testAnAccountWithoutAPasswordKeepsItsOnlyPasskeyBeforeAnyStepUpAttempt(): void
    {
        $this->user = User::createGuest('Party guest', null);
        $this->stored = [$this->laptop];

        try {
            $this->handler()(new DeletePasskeyCommand($this->user->getId()->toString(), $this->laptop->getPublicId()->toString(), new PasswordStepUp('current-password')));
            self::fail('Removing the only sign-in method must be refused.');
        } catch (LastSignInMethodException $refusal) {
            self::assertSame(['reason' => 'last_sign_in_method'], $refusal->details);
        }

        self::assertSame(0, $this->stepUpAttempts);
        self::assertSame([], $this->writes);
        self::assertSame([], $this->credentialChanges);
    }

    /**
     * Two removals that each saw two passkeys pass the first check; the second to take the
     * account's row lock finds its passkey the last one and keeps it.
     */
    public function testAPasskeyThatAConcurrentRemovalLeftTheLastOneIsKept(): void
    {
        $this->user = User::createGuest('Party guest', null);
        $this->storedUnderLock = [$this->laptop];

        try {
            $this->handler($this->phoneStepUp())(new DeletePasskeyCommand(
                $this->user->getId()->toString(),
                $this->laptop->getPublicId()->toString(),
                new PasskeyStepUp('step-up-challenge', ['id' => 'phone-credential', 'rawId' => 'phone-credential', 'type' => 'public-key', 'response' => []]),
                $this->signedInSession($this->user),
            ));
            self::fail('Removing the only sign-in method must be refused.');
        } catch (LastSignInMethodException) {
        }

        self::assertSame(1, $this->stepUpAttempts);
        self::assertSame([], $this->writes);
        self::assertSame(['rollback'], $this->credentialChanges);
    }

    public function testAnAccountWithAPasswordRemovesItsOnlyPasskey(): void
    {
        $this->stored = [$this->laptop];

        $kept = $this->handler()(new DeletePasskeyCommand($this->user->getId()->toString(), $this->laptop->getPublicId()->toString(), new PasswordStepUp('current-password')));

        self::assertSame([], $kept);
        self::assertSame('remove Laptop in transaction', $this->writes[0] ?? null);
    }

    /** A step-up whose passkey path confirms an assertion of the phone passkey; it counts attempts as the password one does. */
    private function phoneStepUp(): StepUpVerifier
    {
        $throttle = $this->createStub(StepUpAttemptThrottleInterface::class);
        $throttle->method('acquire')->willReturnCallback(function (): void {
            ++$this->stepUpAttempts;
        });
        $options = PublicKeyCredentialRequestOptions::create(random_bytes(32), 'baander.app');
        $verifier = $this->createStub(PasskeyVerifierInterface::class);
        $verifier->method('consumeStepUpChallenge')->willReturn($options);
        $verifier->method('credentialRecordFromArray')->willReturn(self::credentialRecord(0));
        $verifier->method('verifyAuthenticationResponse')->willReturn(self::credentialRecord(1));
        $passkeys = $this->createStub(PasskeyRepositoryInterface::class);
        $passkeys->method('forUser')->willReturn([$this->phone]);

        return new StepUpVerifier(
            $throttle,
            $this->createStub(PasswordHasherInterface::class),
            $this->createStub(TotpVerifierInterface::class),
            $passkeys,
            $verifier,
            new NullLogger(),
        );
    }

    private static function credentialRecord(int $counter): CredentialRecord
    {
        return new CredentialRecord(
            publicKeyCredentialId: 'phone-credential',
            type: 'public-key',
            transports: ['internal'],
            attestationType: 'none',
            trustPath: EmptyTrustPath::create(),
            aaguid: SymfonyUuid::fromString('00000000-0000-0000-0000-000000000000'),
            credentialPublicKey: 'public-key',
            userHandle: 'party-guest',
            counter: $counter,
        );
    }

    private function handler(?StepUpVerifier $stepUp = null): DeletePasskeyHandler
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByUuid')->willReturn($this->user);
        $passkeys = $this->createStub(PasskeyRepositoryInterface::class);
        $passkeys->method('forUser')->willReturnCallback(fn (): array => $this->inTransaction ? $this->storedUnderLock ?? $this->stored : $this->stored);
        $passkeys->method('remove')->willReturnCallback(function (Passkey $passkey): void {
            $this->writes[] = 'remove ' . $passkey->getName() . ($this->inTransaction ? ' in transaction' : '');
        });
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertInstanceOf(PasskeyDeleted::class, $event);
            self::assertTrue($this->user->getId()->equals($event->getUserId()));
            $this->writes[] = 'event ' . $event->getPasskeyId()->toString() . ($this->inTransaction ? ' in transaction' : '');

            return $event;
        });

        return new DeletePasskeyHandler(
            $users,
            $passkeys,
            $stepUp ?? $this->stepUp(),
            $this->credentialChangeRevoker(),
            $this->transaction(),
            $events,
        );
    }
}
