<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler\User;

use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\EnableUserCommand;
use App\Auth\Application\CommandHandler\User\DisableUserHandler;
use App\Auth\Application\CommandHandler\User\EnableUserHandler;
use App\Auth\Application\Exception\LiveConnectionsNotClosedException;
use App\Auth\Application\Service\ChainConnectionCloser;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\DepartureFollowUps;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Exception\UserNotFoundException;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\OAuth\AccessToken;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\AccountDepartureFollowUpInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\ServerControlException;
use App\Shared\Application\Port\ServerNotRunningException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\Deletions;
use App\Tests\Fixtures\Auth\AccountDeletions;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Disabling advances the credential epoch, takes the user out of what the account departure
 * participants hold them in and ends every session in one transaction, then runs the account
 * departure follow-ups and closes the user's live connections; disable and enable are idempotent.
 */
final class DisableEnableUserHandlersTest extends TestCase
{
    /** The user as the lookup reads them, before the disable's transaction. */
    private User $user;
    /** The user as the repository reads them under the row lock; a copy, as each read of the row is. */
    private ?User $locked = null;
    private bool $deletionBeganAtLock = false;
    /** The stored name when the lock is granted, when another change renamed the user in between. */
    private ?string $nameAtLock = null;
    /** @var list<string> what happened, in order; "+" marks a step inside the transaction */
    private array $log = [];
    private bool $inTransaction = false;
    private ?\Throwable $refreshRevocationFailure = null;
    private ?\Throwable $liveConnectionsFailure = null;
    private ?\Throwable $followUpFailure = null;
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->user = User::register(new Email('member@baander.app'), 'hashed-password', 'Member');
    }

    /**
     * Under the account's row lock the disable advances the credential epoch, as a credential
     * change does, so a sign-in verified before the disable issues nothing after it.
     */
    public function testDisablingAdvancesTheCredentialEpochAndRevokesEveryTokenInTheSameTransaction(): void
    {
        $returned = $this->disableHandler()(new DisableUserCommand('member@baander.app'));

        self::assertTrue($returned->isDisabled());
        self::assertSame(
            ['begin', '+lock and read user', '+lock credential epoch', '+save', '+depart access ended', '+advance credential epoch', '+revoke refresh tokens', '+revoke access tokens', 'commit', 'follow up departure', 'close live connections'],
            $this->log,
            'The follow-ups and the close run after the commit, so a reconnect cannot pass on a token the commit has not yet revoked.',
        );
    }

    public function testDisablingByPublicIdFindsTheSameUser(): void
    {
        $returned = $this->disableHandler()(new DisableUserCommand($this->user->getPublicId()->toString()));

        self::assertTrue($returned->isDisabled());
        self::assertTrue($returned->getId()->equals($this->user->getId()));
    }

    /**
     * A change committed between the lookup and the lock stays: the disable saves the user as
     * read under the lock, and the admin API and the console render that user.
     */
    public function testTheDisableSavesAndAnswersWithTheUserAsReadUnderTheLock(): void
    {
        $this->nameAtLock = 'Renamed Member';

        $returned = $this->disableHandler()(new DisableUserCommand('member@baander.app'));

        self::assertSame($this->locked, $returned);
        self::assertSame(['Renamed Member', true], [$returned->getName(), $returned->isDisabled()]);
        self::assertSame(['Member', false], [$this->user->getName(), $this->user->isDisabled()], 'The lookup\'s copy is not what the disable writes.');
    }

    public function testDisablingADisabledUserSucceedsWithoutChange(): void
    {
        $this->user->disable();

        $returned = $this->disableHandler()(new DisableUserCommand('member@baander.app'));

        self::assertSame($this->user, $returned, 'The admin API renders the returned user.');
        self::assertTrue($this->user->isDisabled());
        self::assertSame(['follow up departure', 'close live connections'], $this->log, 'Repeating the disable retries the follow-ups and closing live connections.');
    }

    public function testWithoutAWebServerInThisContainerTheDisableSucceedsAndSaysConnectionsWereNotClosed(): void
    {
        $this->liveConnectionsFailure = new ServerNotRunningException();

        $returned = $this->disableHandler()(new DisableUserCommand('member@baander.app'));

        self::assertTrue($returned->isDisabled());
        self::assertSame(['begin', '+lock and read user', '+lock credential epoch', '+save', '+depart access ended', '+advance credential epoch', '+revoke refresh tokens', '+revoke access tokens', 'commit', 'follow up departure'], $this->log);
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('web container', $this->warnings[0]);
    }

    public function testAWebServerThatCannotCloseTheConnectionsFailsTheDisableAfterItCommitted(): void
    {
        $this->liveConnectionsFailure = new ServerControlException('the web server did not answer within 5 seconds');

        try {
            $this->disableHandler()(new DisableUserCommand('member@baander.app'));
            self::fail('A failed close must be reported.');
        } catch (LiveConnectionsNotClosedException $exception) {
            self::assertSame(
                'User "member@baander.app" is disabled and its tokens are revoked, but its open WebSocket connections '
                . 'were not closed: the web server did not answer within 5 seconds. Disable the user again to retry.',
                $exception->getMessage(),
            );
        }

        self::assertTrue($this->locked?->isDisabled());
        self::assertSame(['begin', '+lock and read user', '+lock credential epoch', '+save', '+depart access ended', '+advance credential epoch', '+revoke refresh tokens', '+revoke access tokens', 'commit', 'follow up departure'], $this->log);
    }

    public function testAFailureWhileRevokingAbortsTheTransactionThatSavesTheDisable(): void
    {
        $this->refreshRevocationFailure = new \RuntimeException('database unavailable');

        $failure = null;
        try {
            $this->disableHandler()(new DisableUserCommand('member@baander.app'));
        } catch (\RuntimeException $exception) {
            $failure = $exception;
        }

        self::assertSame($this->refreshRevocationFailure, $failure, 'A failed revocation must fail the disable.');
        // The save, the departure and the epoch ran inside the transaction that the failure rolled back.
        self::assertSame(['begin', '+lock and read user', '+lock credential epoch', '+save', '+depart access ended', '+advance credential epoch', 'rollback'], $this->log, 'A rolled back disable runs no follow-up.');
    }

    public function testAFailingFollowUpIsLoggedAndTheDisableStillStandsAndClosesTheConnections(): void
    {
        $this->followUpFailure = new \RuntimeException('transcode store unavailable');

        $returned = $this->disableHandler()(new DisableUserCommand('member@baander.app'));

        self::assertTrue($returned->isDisabled());
        self::assertSame(['begin', '+lock and read user', '+lock credential epoch', '+save', '+depart access ended', '+advance credential epoch', '+revoke refresh tokens', '+revoke access tokens', 'commit', 'close live connections'], $this->log);
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('follow-up failed', $this->warnings[0]);
    }

    /**
     * The guard refuses an account that is not a guest past the instant, as it refuses a guest
     * extended since the expiry query found it; nothing runs after the transaction.
     */
    public function testTheGuestExpiryGuardThatRefusesRunsNoFollowUpAndClosesNothing(): void
    {
        $returned = $this->disableHandler()(new DisableUserCommand('member@baander.app', onlyIfGuestExpiredAt: new \DateTimeImmutable()));

        self::assertSame($this->user, $returned);
        self::assertFalse($returned->isDisabled());
        self::assertSame(['begin', '+lock and read user', 'commit'], $this->log);
    }

    public function testEnablingADisabledUserSavesIt(): void
    {
        $this->user->disable();

        $returned = $this->enableHandler()(new EnableUserCommand('member@baander.app'));

        self::assertSame($this->locked, $returned, 'The admin API renders the returned user.');
        self::assertFalse($returned->isDisabled());
        self::assertSame(['begin', '+lock and read user', '+save', 'commit'], $this->log);
    }

    public function testAnAccountWhoseDeletionBeganWhileTheLockWaitedIsNotEnabled(): void
    {
        $this->user->disable();
        $this->deletionBeganAtLock = true;

        try {
            $this->enableHandler()(new EnableUserCommand('member@baander.app'));
            self::fail('The account is on its way out.');
        } catch (UserNotFoundException) {
        }

        self::assertSame(['begin', '+lock and read user', 'rollback'], $this->log);
    }

    public function testEnablingAnEnabledUserSucceedsWithoutChange(): void
    {
        $this->enableHandler()(new EnableUserCommand('member@baander.app'));

        self::assertFalse($this->user->isDisabled());
        self::assertSame([], $this->log);
    }

    public function testAnUnknownUserIsNotFoundOnBothPaths(): void
    {
        foreach ([
            fn () => $this->disableHandler()(new DisableUserCommand('nobody@baander.app')),
            fn () => $this->disableHandler()(new DisableUserCommand(Uuid::generate()->toString())),
            fn () => $this->enableHandler()(new EnableUserCommand('nobody@baander.app')),
            fn () => $this->enableHandler()(new EnableUserCommand('not-a-uuid')),
        ] as $action) {
            try {
                $action();
                self::fail('An unknown user must not be found.');
            } catch (NotFoundException) {
            }
        }

        self::assertSame([], $this->log);
    }

    public function testAFollowUpThatFailsLeavesTheNextFollowUpToRun(): void
    {
        $failing = $this->createStub(AccountDepartureFollowUpInterface::class);
        $failing->method('departed')->willThrowException(new \RuntimeException('transcode store unavailable'));

        $this->disableHandler([$failing, $this->departureFollowUp()])(new DisableUserCommand('member@baander.app'));

        self::assertSame(['begin', '+lock and read user', '+lock credential epoch', '+save', '+depart access ended', '+advance credential epoch', '+revoke refresh tokens', '+revoke access tokens', 'commit', 'follow up departure', 'close live connections'], $this->log);
        self::assertCount(1, $this->warnings);
    }

    /**
     * @param ?list<AccountDepartureFollowUpInterface> $followUps
     */
    private function disableHandler(?array $followUps = null): DisableUserHandler
    {
        $accessTokens = $this->createStub(AccessTokenRepositoryInterface::class);
        $accessTokens->method('revokeForUser')->willReturnCallback(function (Uuid $userId, ?AccessToken $keep): array {
            self::assertTrue($this->user->getId()->equals($userId));
            self::assertNull($keep);
            $this->record('revoke access tokens');

            return [];
        });

        $refreshTokens = $this->createStub(RefreshTokenRepositoryInterface::class);
        $refreshTokens->method('revokeForUser')->willReturnCallback(function (Uuid $userId, ?AccessToken $keep): void {
            self::assertTrue($this->user->getId()->equals($userId));
            self::assertNull($keep);
            if ($this->refreshRevocationFailure !== null) {
                throw $this->refreshRevocationFailure;
            }
            $this->record('revoke refresh tokens');
        });

        $liveConnections = $this->createStub(LiveConnectionsPortInterface::class);
        $liveConnections->method('closeForUser')->willReturnCallback(function (Uuid $userId): int {
            self::assertTrue($this->user->getId()->equals($userId));
            if ($this->liveConnectionsFailure !== null) {
                throw $this->liveConnectionsFailure;
            }
            $this->record('close live connections');

            return 2;
        });

        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context): void {
            $this->warnings[] = (string) $message;
        });

        $users = $this->userRepository();

        return new DisableUserHandler(
            new UserLookup($users),
            $users,
            new CredentialChangeRevoker($users, $accessTokens, $refreshTokens, $this->createStub(AppKeyRepositoryInterface::class), new ChainConnectionCloser($liveConnections, new NullLogger())),
            Deletions::withoutLock($this->transaction()),
            new SuperAdminContinuity($users),
            $liveConnections,
            $logger,
            [$this->departureParticipant()],
            new DepartureFollowUps($followUps ?? [$this->departureFollowUp()], $logger),
        );
    }

    private function departureFollowUp(): AccountDepartureFollowUpInterface
    {
        $followUp = $this->createStub(AccountDepartureFollowUpInterface::class);
        $followUp->method('departed')->willReturnCallback(function (Uuid $userId): void {
            self::assertTrue($this->user->getId()->equals($userId));
            if ($this->followUpFailure !== null) {
                throw $this->followUpFailure;
            }
            $this->record('follow up departure');
        });

        return $followUp;
    }

    private function departureParticipant(): AccountDepartureParticipantInterface
    {
        $participant = $this->createStub(AccountDepartureParticipantInterface::class);
        $participant->method('depart')->willReturnCallback(function (Uuid $userId, AccountDepartureReason $reason): void {
            self::assertTrue($this->user->getId()->equals($userId));
            $this->record('depart ' . match ($reason) {
                AccountDepartureReason::DeletionBegan => 'deletion began',
                AccountDepartureReason::AccountDeleted => 'account deleted',
                AccountDepartureReason::AccessEnded => 'access ended',
            });
        });

        return $participant;
    }

    private function enableHandler(): EnableUserHandler
    {
        $users = $this->userRepository();

        return new EnableUserHandler(new UserLookup($users), $users, $this->transaction());
    }

    private function userRepository(): UserRepositoryInterface
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByPublicId')->willReturnCallback(fn (PublicId $id): ?User => $id->equals($this->user->getPublicId()) ? $this->user : null);
        $users->method('findByUuid')->willReturnCallback(
            fn (Uuid $id): ?User => $id->equals($this->user->getId()) ? $this->user : null,
        );
        $users->method('findByEmail')->willReturnCallback(
            fn (Email $email): ?User => $email->toString() === $this->user->getEmail() ? $this->user : null,
        );
        $users->method('save')->willReturnCallback(function (User $user): void {
            self::assertSame($this->locked ?? $this->user, $user, 'A disable saves the user read under the lock.');
            $this->record('save');
        });
        $users->method('lockAndFind')->willReturnCallback(function (Uuid $id): User {
            self::assertTrue($this->user->getId()->equals($id));
            $this->record('lock and read user');
            $state = clone $this->user->getState();
            $state->name = $this->nameAtLock ?? $state->name;
            $this->locked = User::reconstitute($state);
            if ($this->deletionBeganAtLock) {
                $this->locked = AccountDeletions::begun($this->locked);
            }

            return $this->locked;
        });
        $users->method('lockCredentialEpoch')->willReturnCallback(function (Uuid $id): int {
            self::assertTrue($this->user->getId()->equals($id));
            $this->record('lock credential epoch');

            return 3;
        });
        $users->method('advanceCredentialEpoch')->willReturnCallback(function (Uuid $id): int {
            self::assertTrue($this->user->getId()->equals($id));
            $this->record('advance credential epoch');

            return 4;
        });

        return $users;
    }

    private function transaction(): TransactionPortInterface
    {
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->log[] = 'begin';
            $this->inTransaction = true;
            try {
                $result = $operation();
            } catch (\Throwable $exception) {
                $this->log[] = 'rollback';
                throw $exception;
            } finally {
                $this->inTransaction = false;
            }
            $this->log[] = 'commit';

            return $result;
        });

        return $transaction;
    }

    private function record(string $step): void
    {
        $this->log[] = ($this->inTransaction ? '+' : '') . $step;
    }
}
