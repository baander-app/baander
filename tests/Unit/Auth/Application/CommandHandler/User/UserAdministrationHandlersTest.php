<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\CommandHandler\User;

use App\Auth\Application\CommandHandler\User\DeleteUserHandler;
use App\Auth\Application\CommandHandler\User\RenameUserHandler;
use App\Auth\Application\CommandHandler\User\SetUserRolesHandler;
use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Command\User\RenameUserCommand;
use App\Auth\Application\Command\User\SetUserRolesCommand;
use App\Auth\Application\Exception\LiveConnectionsNotClosedException;
use App\Auth\Application\QueryHandler\User\ListUsersHandler;
use App\Auth\Application\Query\User\ListUsersQuery;
use App\Auth\Application\Service\ChainConnectionCloser;
use App\Auth\Application\Service\CredentialChangeRevoker;
use App\Auth\Application\Service\SuperAdminContinuity;
use App\Auth\Application\Service\UserLookup;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\RefreshTokenRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Application\Port\LiveConnectionsPortInterface;
use App\Shared\Application\Port\ServerControlException;
use App\Shared\Application\Port\ServerNotRunningException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\AccountDeletions;
use App\Tests\Fixtures\Shared\Deletions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** The rename, delete, role and list use cases behind the admin panel and the app:user:* commands. */
final class UserAdministrationHandlersTest extends TestCase
{
    /** The transaction after which nobody can use the account any more. */
    private const array ENDED = ['begin', '+lock and read user', '+lock user', '+begin deletion', '+depart deletion began', 'commit'];

    private User $user;
    /** @var list<string> what happened, in order; "+" marks a step inside the transaction */
    private array $log = [];
    private bool $inTransaction = false;
    private ?\Throwable $liveConnectionsFailure = null;
    private ?\Throwable $departureFailure = null;
    private int $deadlocks = 0;
    private bool $deletedBeforeTheLock = false;
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->user = User::register(new Email('member@baander.app'), 'hashed-password', 'Member');
    }

    public function testRenamingSavesTheNewName(): void
    {
        $renamed = $this->renameHandler()(new RenameUserCommand('member@baander.app', 'Renamed Member'));

        self::assertSame($this->user, $renamed);
        self::assertSame('Renamed Member', $this->user->getName());
        self::assertSame(['save'], $this->log);
    }

    public function testRenamingToTheCurrentNameSucceedsWithoutChange(): void
    {
        $this->renameHandler()(new RenameUserCommand($this->user->getPublicId()->toString(), 'Member'));

        self::assertSame([], $this->log);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejectedNames(): iterable
    {
        yield 'empty' => ['', RenameUserHandler::BLANK_NAME];
        yield 'spaces only' => ['   ', RenameUserHandler::BLANK_NAME];
        yield '256 characters' => [str_repeat('æ', 256), RenameUserHandler::NAME_TOO_LONG];
    }

    #[DataProvider('rejectedNames')]
    public function testRenamingRejectsABlankOrTooLongName(string $name, string $message): void
    {
        try {
            $this->renameHandler()(new RenameUserCommand('member@baander.app', $name));
            self::fail('The name must be rejected.');
        } catch (InvalidInputException $exception) {
            self::assertSame($message, $exception->getMessage());
            self::assertSame(['name' => [$message]], $exception->details);
        }

        self::assertSame('Member', $this->user->getName());
        self::assertSame([], $this->log);
    }

    public function testRenamingAcceptsA255CharacterName(): void
    {
        $this->renameHandler()(new RenameUserCommand('member@baander.app', str_repeat('æ', 255)));

        self::assertSame(str_repeat('æ', 255), $this->user->getName());
    }

    public function testSettingRolesReplacesThemAndSaves(): void
    {
        $user = $this->rolesHandler()(new SetUserRolesCommand('member@baander.app', ['ROLE_USER', 'ROLE_ADMIN']));

        self::assertSame(['ROLE_USER', 'ROLE_ADMIN'], $user->getRoles());
        self::assertSame(['begin', '+save', 'commit'], $this->log);
    }

    public function testSettingTheCurrentRolesSucceedsWithoutChange(): void
    {
        $this->rolesHandler()(new SetUserRolesCommand('member@baander.app', ['ROLE_USER']));

        self::assertSame([], $this->log);
    }

    public function testSettingAnUnknownRoleIsInvalidInput(): void
    {
        try {
            $this->rolesHandler()(new SetUserRolesCommand('member@baander.app', ['ROLE_OWNER']));
            self::fail('An unknown role must be rejected.');
        } catch (InvalidInputException $exception) {
            self::assertStringContainsString('ROLE_OWNER', $exception->getMessage());
        }

        self::assertSame(['ROLE_USER'], $this->user->getRoles());
        self::assertSame([], $this->log);
    }

    public function testDeletingRemovesTheNamedUserAndThenClosesTheirConnections(): void
    {
        $this->deleteHandler()(new DeleteUserCommand($this->user->getPublicId()->toString()));

        self::assertSame(
            [...self::ENDED, 'close live connections', ...$this->gone(), 'close live connections'],
            $this->log,
            'The participants take the user out under the user\'s row lock before the row goes. Live connections close after the commit that '
            . 'ends the account, so a reconnect cannot pass on a token that is not revoked yet.',
        );
    }

    public function testWithoutAWebServerInThisContainerTheDeletionSucceedsAndSaysConnectionsWereNotClosed(): void
    {
        $this->liveConnectionsFailure = new ServerNotRunningException();

        $this->deleteHandler()(new DeleteUserCommand('member@baander.app'));

        self::assertSame([...self::ENDED, ...$this->gone()], $this->log);
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('No web server runs in this container', $this->warnings[0]);
    }

    public function testAWebServerThatCannotCloseTheConnectionsFailsTheDeletionAfterItCommitted(): void
    {
        $this->liveConnectionsFailure = new ServerControlException('the web server did not answer within 5 seconds');

        try {
            $this->deleteHandler()(new DeleteUserCommand('member@baander.app'));
            self::fail('A failed close must be reported.');
        } catch (LiveConnectionsNotClosedException $exception) {
            self::assertSame(
                'User "member@baander.app" is deleted, but its open WebSocket connections were not closed: '
                . 'the web server did not answer within 5 seconds. The web server closes them within a minute.',
                $exception->getMessage(),
            );
        }

        self::assertSame([...self::ENDED, ...$this->gone()], $this->log);
    }

    public function testAFailingParticipantRollsTheDeletionBack(): void
    {
        $this->departureFailure = new \RuntimeException('participant failed');

        $failure = null;
        try {
            $this->deleteHandler()(new DeleteUserCommand('member@baander.app'));
        } catch (\RuntimeException $exception) {
            $failure = $exception;
        }

        self::assertSame($this->departureFailure, $failure, 'The participant\'s failure must fail the deletion.');
        self::assertSame([...array_slice(self::ENDED, 0, 4), 'rollback'], $this->log, 'The account is as it was, and no connection is closed.');
    }

    public function testADeadlockedDeletionRunsAgainAndClosesTheConnectionsOnce(): void
    {
        $this->deadlocks = 2;

        $this->deleteHandler()(new DeleteUserCommand('member@baander.app'));

        $rolledBack = ['begin', '+lock user', '+depart account deleted', 'rollback'];
        self::assertSame(
            [...self::ENDED, 'close live connections', ...$rolledBack, ...$rolledBack, ...$this->gone(), 'close live connections'],
            $this->log,
        );
    }

    public function testAUserDeletedBeforeTheLockIsGrantedIsNotDeletedAgain(): void
    {
        $this->deletedBeforeTheLock = true;

        $this->deleteHandler()(new DeleteUserCommand('member@baander.app'));

        self::assertSame(['begin', '+lock and read user', 'commit', 'close live connections', 'begin', '+lock user', 'commit', 'close live connections'], $this->log);
    }

    public function testAnUnknownUserIsNotFoundAndNothingChanges(): void
    {
        foreach ([
            fn () => $this->renameHandler()(new RenameUserCommand('nobody@baander.app', 'Nobody')),
            fn () => $this->rolesHandler()(new SetUserRolesCommand(Uuid::generate()->toString(), ['ROLE_ADMIN'])),
            fn () => $this->deleteHandler()(new DeleteUserCommand('not-a-uuid')),
        ] as $action) {
            try {
                $action();
                self::fail('An unknown user must not be found.');
            } catch (NotFoundException) {
            }
        }

        self::assertSame([], $this->log);
    }

    public function testListingPassesTheFiltersAndPage(): void
    {
        $page = $this->listHandler()(new ListUsersQuery('ROLE_ADMIN', true, 10, 20));

        self::assertSame([$this->user], $page->users);
        self::assertSame(42, $page->total);
        self::assertSame(['findAll ROLE_ADMIN 1 10 20', 'count ROLE_ADMIN 1'], $this->log);
    }

    /** @return iterable<string, array{ListUsersQuery}> */
    public static function rejectedListings(): iterable
    {
        yield 'unknown role' => [new ListUsersQuery(role: 'ROLE_OWNER')];
        yield 'limit 0' => [new ListUsersQuery(limit: 0)];
        yield 'limit above the maximum' => [new ListUsersQuery(limit: ListUsersQuery::MAX_LIMIT + 1)];
        yield 'negative offset' => [new ListUsersQuery(offset: -1)];
    }

    #[DataProvider('rejectedListings')]
    public function testListingRejectsAnUnknownRoleOrAPageOutOfRange(ListUsersQuery $query): void
    {
        $this->expectException(InvalidInputException::class);

        $this->listHandler()($query);
    }

    private function renameHandler(): RenameUserHandler
    {
        $users = $this->userRepository();

        return new RenameUserHandler(new UserLookup($users), $users);
    }

    private function rolesHandler(): SetUserRolesHandler
    {
        $users = $this->userRepository();

        return new SetUserRolesHandler(new UserLookup($users), $users, $this->transaction(), new SuperAdminContinuity($users));
    }

    private function deleteHandler(): DeleteUserHandler
    {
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

        return AccountDeletions::handler(
            $users,
            new CredentialChangeRevoker(
                $users,
                $this->createStub(AccessTokenRepositoryInterface::class),
                $this->createStub(RefreshTokenRepositoryInterface::class),
                $this->createStub(AppKeyRepositoryInterface::class),
                new ChainConnectionCloser($liveConnections, new NullLogger()),
            ),
            Deletions::withoutLock($this->transaction()),
            [$this->departureParticipant()],
            liveConnections: $liveConnections,
            logger: $logger,
        );
    }

    /** @return list<string> the transaction in which the account goes */
    private function gone(): array
    {
        return ['begin', '+lock user', '+depart account deleted', '+delete ' . $this->user->getId()->toString(), 'commit'];
    }

    private function departureParticipant(): AccountDepartureParticipantInterface
    {
        $participant = $this->createStub(AccountDepartureParticipantInterface::class);
        $participant->method('depart')->willReturnCallback(function (Uuid $userId, AccountDepartureReason $reason): void {
            self::assertTrue($this->user->getId()->equals($userId));
            if ($this->departureFailure !== null) {
                throw $this->departureFailure;
            }
            $this->record($reason === AccountDepartureReason::DeletionBegan ? 'depart deletion began' : 'depart account deleted');
        });

        return $participant;
    }

    private function listHandler(): ListUsersHandler
    {
        return new ListUsersHandler($this->userRepository());
    }

    private function userRepository(): UserRepositoryInterface
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByPublicId')->willReturnCallback(
            fn (PublicId $id): ?User => $id->equals($this->user->getPublicId()) ? $this->user : null,
        );
        $users->method('findByEmail')->willReturnCallback(
            fn (Email $email): ?User => $email->toString() === $this->user->getEmail() ? $this->user : null,
        );
        $users->method('save')->willReturnCallback(function (User $user): void {
            self::assertSame($this->user, $user);
            $this->record('save');
        });
        $users->method('delete')->willReturnCallback(function (Uuid $id): void {
            if ($this->deadlocks > 0) {
                --$this->deadlocks;
                throw new TransactionDeadlockException(new \RuntimeException('deadlock detected'));
            }
            $this->record('delete ' . $id->toString());
        });
        $users->method('lockAndFind')->willReturnCallback(function (): ?User {
            $this->record('lock and read user');

            return $this->deletedBeforeTheLock ? null : $this->user;
        });
        $users->method('beginDeletion')->willReturnCallback(fn () => $this->record('begin deletion'));
        $users->method('lockCredentialEpoch')->willReturnCallback(function (Uuid $id): ?int {
            self::assertTrue($this->user->getId()->equals($id));
            $this->record('lock user');

            return $this->deletedBeforeTheLock ? null : 1;
        });
        $users->method('findAll')->willReturnCallback(function (?string $role, ?bool $disabled, int $limit, int $offset): array {
            $this->log[] = sprintf('findAll %s %d %d %d', $role, $disabled, $limit, $offset);

            return [$this->user];
        });
        $users->method('count')->willReturnCallback(function (?string $role, ?bool $disabled): int {
            $this->log[] = sprintf('count %s %d', $role, $disabled);

            return 42;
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
