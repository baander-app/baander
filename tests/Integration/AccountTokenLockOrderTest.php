<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\ChangeEmailCommand;
use App\Auth\Application\Command\User\ChangeOwnEmailCommand;
use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Application\Command\User\DisableUserCommand;
use App\Auth\Application\Command\User\ResetPasswordCommand;
use App\Auth\Application\Command\User\VerifyEmailCommand;
use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\Exception\EmailVerificationException;
use App\Auth\Application\Port\EmailVerificationTokenRepositoryInterface;
use App\Auth\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\Email;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\QuickPassword;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

/**
 * Account writers that race on one user through the production kernel, with real PostgreSQL and
 * Redis: email verification, both email changes, a password reset and change, reset and
 * verification requests, and account deletion. Every writer of a user's verification and reset
 * tokens locks the user's row first, so the request that arrives second waits on that row while it
 * holds no token row, and neither side ends in a deadlock.
 *
 * In each race the test holds the user's row, or a writer's whole change, in a transaction of its
 * own; a child process sends the competing request over its own PostgreSQL session (the
 * SessionRequestRaces child), and once that session waits on this one, the test runs its writer's
 * command in the same transaction and commits.
 */
final class AccountTokenLockOrderTest extends TestCase
{
    use SessionRequestRaces;

    private const string NEW_PASSWORD = 'lock-order-new-password';

    /** @var list<User> */
    private array $created = [];

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $user) {
            $userId = $user->getId()->toString();
            // The production kernel's writes commit outside any test transaction; durable events
            // have no user foreign key and leave with the account that produced them.
            $this->connection->executeStatement("DELETE FROM domain_event_outbox WHERE payload->>'user_id' = ?", [$userId]);
            $this->connection->executeStatement('DELETE FROM oauth_access_tokens WHERE user_id = ?', [$userId]);
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    public function testAVerificationOfTheCurrentAddressWaitsForADeletionAndIsRefused(): void
    {
        $user = $this->createUser(verified: false);
        $this->issueVerificationToken($user, (string) $user->getEmail(), 'deleted-account-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/auth/email/verify', ['token' => 'deleted-account-token']),
            fn () => $this->bus()->dispatch(new DeleteUserCommand((string) $user->getEmail())),
        );

        self::assertSame(400, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        self::assertFalse($this->stored($user), 'The deletion commits.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    public function testAPendingAddressConfirmationWaitsForAResetThatDropsItAndIsRefused(): void
    {
        $user = $this->createUser(verified: true);
        $pending = $this->address('pending');
        $this->requestEmailChange($user, $pending, 'dropped-pending-token');
        $this->issueResetToken($user, 'dropping-reset-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/auth/email/verify', ['token' => 'dropped-pending-token']),
            fn () => $this->bus()->dispatch(new ResetPasswordCommand('dropping-reset-token', self::NEW_PASSWORD)),
        );

        self::assertSame(400, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        $stored = $this->storedUser($user);
        self::assertSame([$user->getEmail(), null], [$stored['email'], $stored['pending_email']], 'The reset dropped the pending address, which stays unconfirmed.');
        self::assertTrue(password_verify(self::NEW_PASSWORD, $stored['password']), 'The reset commits.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    public function testAResetWaitsForAPendingAddressConfirmationThatEndsItsTokenAndIsRefused(): void
    {
        $user = $this->createUser(verified: true);
        $pending = $this->address('pending');
        $this->requestEmailChange($user, $pending, 'confirming-token');
        $this->issueResetToken($user, 'outlived-reset-token');

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest('', '', 'POST', '/api/auth/password/reset', ['token' => 'outlived-reset-token', 'password' => self::NEW_PASSWORD]),
            fn () => $this->bus()->dispatch(new VerifyEmailCommand('confirming-token', $user->getId()->toString())),
        );

        self::assertSame(400, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        $stored = $this->storedUser($user);
        self::assertSame([$pending, null], [$stored['email'], $stored['pending_email']], 'The confirmation commits.');
        self::assertTrue(password_verify(self::PASSWORD, $stored['password']), 'The refused reset left the password.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    /**
     * Verification locks the user's row before its token, and so does the change of one's own
     * address, whose save removes that token: the change waits for the verification at the row
     * and then asks for its address with a link of its own.
     */
    public function testAVerificationAndAnOwnAddressChangeTakeTurnsAtTheUserRow(): void
    {
        $user = $this->createUser(verified: false);
        $this->issueVerificationToken($user, (string) $user->getEmail(), 'turn-taking-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);
        $requested = $this->address('requested');

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'PUT', '/api/auth/me/email', ['email' => $requested, 'currentPassword' => self::PASSWORD]),
            fn () => $this->bus()->dispatch(new VerifyEmailCommand('turn-taking-token', $user->getId()->toString())),
        );

        self::assertSame(202, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        $stored = $this->storedUser($user);
        self::assertNotNull($stored['email_verified_at'], 'The verification commits.');
        self::assertSame($requested, $stored['pending_email']);
        self::assertSame([$requested], $this->verificationTokenAddresses($user), 'The change sent a link for its address.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    public function testAnOwnAddressChangeWaitsForADeletionAndAnswers401(): void
    {
        $user = $this->createUser(verified: true);
        $this->requestEmailChange($user, $this->address('pending'), 'earlier-pending-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'PUT', '/api/auth/me/email', ['email' => $this->address('requested'), 'currentPassword' => self::PASSWORD]),
            fn () => $this->bus()->dispatch(new DeleteUserCommand((string) $user->getEmail())),
        );

        self::assertSame(401, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        self::assertFalse($this->stored($user), 'The deletion commits.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    public function testAResetWaitsForADeletionAndIsRefused(): void
    {
        $user = $this->createUser(verified: true);
        $this->issueResetToken($user, 'deleted-account-reset-token');

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest('', '', 'POST', '/api/auth/password/reset', ['token' => 'deleted-account-reset-token', 'password' => self::NEW_PASSWORD]),
            fn () => $this->bus()->dispatch(new DeleteUserCommand((string) $user->getEmail())),
        );

        self::assertSame(400, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        self::assertFalse($this->stored($user), 'The deletion commits.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    /**
     * The reset ends every session, the one that asked for the change included, so the change
     * is refused for its session once the reset commits.
     */
    public function testAPasswordChangeWaitsForAResetAndIsRefusedForTheSessionTheResetEnded(): void
    {
        $user = $this->createUser(verified: true);
        $this->issueResetToken($user, 'competing-reset-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'PUT', '/api/auth/me/password', ['currentPassword' => self::PASSWORD, 'newPassword' => 'lock-order-own-password']),
            fn () => $this->bus()->dispatch(new ResetPasswordCommand('competing-reset-token', self::NEW_PASSWORD)),
        );

        self::assertSame(401, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        self::assertSame('credentials_changed', $race['answer']['body']['error']['details']['reason'] ?? null);
        self::assertTrue(password_verify(self::NEW_PASSWORD, $this->storedUser($user)['password']), 'The reset commits.');
        $this->assertWaitedOnTheUserRowAlone($user, $race);
    }

    /**
     * A reset request for the address an operator's change replaces waits for the change at the
     * user's row and then finds the address gone: it answers as for any address and stores no
     * token that a link to the previous address could redeem.
     */
    public function testAResetRequestForTheAddressAnOperatorChangeReplacesIssuesNothing(): void
    {
        $user = $this->createUser(verified: true);
        $previous = (string) $user->getEmail();
        $replacement = $this->address('replacement');

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest('', '', 'POST', '/api/auth/password/reset-request', ['email' => $previous]),
            hold: fn () => $this->bus()->dispatch(new ChangeEmailCommand($user->getPublicId()->toString(), $replacement)),
        );

        self::assertSame(200, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        self::assertSame($replacement, $this->storedUser($user)['email'], 'The change commits.');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM password_reset_tokens WHERE user_id = ?', [$user->getId()->toString()]), 'No reset token outlives the change.');
        self::assertSame('users ' . $user->getId()->toString(), $race['waitedOn']);
    }

    /**
     * A resend that arrives while the user's own change of address holds the user's row waits for
     * it and sends its link for the address the change asked for.
     */
    public function testAResendWaitsForAnOwnAddressChangeAndSendsForTheNewPendingAddress(): void
    {
        $user = $this->createUser(verified: true);
        $this->requestEmailChange($user, $this->address('earlier'), 'earlier-link-token');
        [$session, , $keyPath] = $this->signInWithExportedKey($user);
        $requested = $this->address('requested');

        $race = $this->race(
            $user,
            fn (): array => $this->startSessionRequest($keyPath, $session['accessToken'], 'POST', '/api/auth/me/email/verification', []),
            hold: fn () => $this->bus()->dispatch(new ChangeOwnEmailCommand($user->getId()->toString(), $requested, new PasswordStepUp(self::PASSWORD))),
        );

        self::assertSame(200, $race['answer']['status'], json_encode($race, JSON_THROW_ON_ERROR));
        self::assertSame($requested, $this->storedUser($user)['pending_email'], 'The change commits.');
        self::assertSame([$requested], $this->verificationTokenAddresses($user), 'The stored link is for the address the change asked for.');
        self::assertSame('users ' . $user->getId()->toString(), $race['waitedOn']);
    }

    /** An expired guest's link is refused before the confirmation, and the commit spends it. */
    public function testAnExpiredGuestsConfirmationIsRefusedAndSpendsItsToken(): void
    {
        $guest = User::createGuest('Expired guest', new \DateTimeImmutable('+1 hour'));
        $this->users()->save($guest);
        $this->created[] = $guest;
        $this->requestEmailChange($guest, $this->address('guest'), 'expired-guest-token');
        $this->connection->executeStatement("UPDATE users SET guest_expires_at = clock_timestamp() - interval '1 second' WHERE id = ?", [$guest->getId()->toString()]);

        $this->assertVerificationRefused(new VerifyEmailCommand('expired-guest-token', $guest->getId()->toString()));

        self::assertSame([], $this->verificationTokenAddresses($guest), 'The token is spent.');
        self::assertNull($this->storedUser($guest)['email']);
    }

    /**
     * A disabled account's confirmation without a session to keep is refused inside the change,
     * which rolls back, so the link stays for the account once it is enabled again.
     */
    public function testADisabledAccountsConfirmationWithoutAKeptSessionIsRefusedAndKeepsItsToken(): void
    {
        $user = $this->createUser(verified: true);
        $pending = $this->address('pending');
        $this->requestEmailChange($user, $pending, 'disabled-account-token');
        $this->bus()->dispatch(new DisableUserCommand((string) $user->getEmail()));

        $this->assertVerificationRefused(new VerifyEmailCommand('disabled-account-token', $user->getId()->toString()));

        self::assertSame([$pending], $this->verificationTokenAddresses($user), 'The token is kept.');
        $stored = $this->storedUser($user);
        self::assertSame([$user->getEmail(), $pending], [$stored['email'], $stored['pending_email']]);
    }

    /**
     * Runs a race: inside one transaction of this test, $hold takes the user's row (by default the
     * row lock alone), the child sends its request, and once the child's session waits on this
     * one, $then runs the competing writer's command before the commit.
     *
     * @param \Closure(): array{process: resource, output: resource, application: string} $request
     * @param \Closure(): mixed|null                                                     $then
     * @param \Closure(): mixed|null                                                     $hold
     *
     * @return array{answer: array{status: int, body: mixed}, waitedOn: string, lockedTokenTables: list<string>}
     */
    private function race(User $user, \Closure $request, ?\Closure $then = null, ?\Closure $hold = null): array
    {
        $hold ??= fn (): ?int => $this->users()->lockCredentialEpoch($user->getId());
        $this->connection->beginTransaction();
        try {
            $hold();
            $child = $request();
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            throw $failure;
        }
        try {
            $waitedOn = $this->awaitWaitOnThisSessionsRow($child);
            $lockedTokenTables = $this->lockedTokenTables($user);
            if ($then !== null) {
                $then();
            }
            $this->connection->commit();
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            $this->abandon($child);
            throw $failure;
        }

        return ['answer' => $this->finish($child), 'waitedOn' => $waitedOn, 'lockedTokenTables' => $lockedTokenTables];
    }

    /**
     * The child waited on the user's row and, while it waited, held none of the user's token rows.
     *
     * @param array{waitedOn: string, lockedTokenTables: list<string>} $race
     */
    private function assertWaitedOnTheUserRowAlone(User $user, array $race): void
    {
        self::assertSame('users ' . $user->getId()->toString(), $race['waitedOn'], 'The child waits on the user\'s row.');
        self::assertSame([], $race['lockedTokenTables'], 'The waiting child holds none of the user\'s token rows.');
    }

    /**
     * Waits until the child's session waits on a lock this test's transaction holds, and answers the
     * table and key of the row it waits on, or the type of the lock when it holds no tuple lock.
     *
     * @param array{process: resource, output: resource, application: string} $child
     */
    private function awaitWaitOnThisSessionsRow(array $child): string
    {
        $holder = (int) $this->connection->fetchOne('SELECT pg_backend_pid()');
        $startupDeadline = microtime(true) + self::CHILD_STARTUP_SECONDS;
        $lockDeadline = null;
        while (true) {
            $this->observer()->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            // A row lock's waiter holds the tuple lock on the row version it waits for. Each
            // reference to pg_locks reads the lock table anew, so one materialized read shows the
            // wait and its tuple lock together.
            $wait = $this->observer()->fetchAssociative(
                <<<'SQL'
                    WITH locks AS MATERIALIZED (SELECT * FROM pg_locks)
                    SELECT waiting.locktype, relation.relname AS row_table, format('(%s,%s)', tuple.page, tuple.tuple) AS row_version
                    FROM pg_stat_activity activity
                    JOIN locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted
                    LEFT JOIN locks tuple ON tuple.pid = activity.pid AND tuple.locktype = 'tuple' AND tuple.granted
                    LEFT JOIN pg_class relation ON relation.oid = tuple.relation
                    WHERE activity.application_name = ? AND ? = ANY (pg_blocking_pids(activity.pid))
                    LIMIT 1
                    SQL,
                [$child['application'], $holder],
            );
            if ($wait !== false) {
                return $wait['row_table'] === null ? (string) $wait['locktype'] : $wait['row_table'] . ' ' . $this->observer()->fetchOne(
                    'SELECT ' . ($wait['row_table'] === 'users' ? 'id' : 'user_id') . ' FROM ' . $wait['row_table'] . ' WHERE ctid = CAST(? AS tid)',
                    [$wait['row_version']],
                );
            }
            // The child names its session after booting its production kernel; cold compilation is not lock-wait time.
            $registered = $this->observer()->fetchOne('SELECT 1 FROM pg_stat_activity WHERE application_name = ?', [$child['application']]) !== false;
            if ($registered && $lockDeadline === null) {
                $lockDeadline = microtime(true) + self::LOCK_WAIT_SECONDS;
            }
            $running = proc_get_status($child['process'])['running'];
            if (microtime(true) > ($lockDeadline ?? $startupDeadline) || !$running) {
                rewind($child['output']);
                $output = (string) stream_get_contents($child['output']);
                $this->abandon($child);
                self::fail('The child must wait on a lock this test holds: ' . $output);
            }
            usleep(5000);
        }
    }

    /**
     * The tables whose row of the user another transaction holds in a mode FOR KEY SHARE waits for:
     * a delete, or an update of the row's key.
     *
     * @return list<string>
     */
    private function lockedTokenTables(User $user): array
    {
        $locked = [];
        foreach (['email_verification_tokens', 'password_reset_tokens'] as $table) {
            try {
                $this->observer()->fetchOne('SELECT 1 FROM ' . $table . ' WHERE user_id = ? FOR KEY SHARE NOWAIT', [$user->getId()->toString()]);
            } catch (DriverException $refused) {
                if ($refused->getSQLState() !== '55P03') {
                    throw $refused;
                }
                $locked[] = $table;
            }
        }

        return $locked;
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function abandon(array $child): void
    {
        if (is_resource($child['process'])) {
            if (proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
            proc_close($child['process']);
        }
    }

    private function assertVerificationRefused(VerifyEmailCommand $command): void
    {
        try {
            $this->bus()->dispatch($command);
            self::fail('The verification must be refused.');
        } catch (\Throwable $refusal) {
            self::assertInstanceOf(EmailVerificationException::class, HandlerFailure::cause($refusal), (string) $refusal);
        }
    }

    private function address(string $label): string
    {
        return 'lock-order-' . $label . '-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app';
    }

    private function users(): UserRepositoryInterface
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        return $users;
    }

    /** An account an operator created, whose address counts as verified, or a registered one whose address does not. */
    private function createUser(bool $verified): User
    {
        $address = new Email($this->address($verified ? 'operator-made' : 'registered'));
        $hash = QuickPassword::hash(self::PASSWORD);
        $user = $verified
            ? User::createByOperator($address, $hash, 'Racing account', ['ROLE_USER'])
            : User::register($address, $hash, 'Racing account');
        $this->users()->save($user);
        $this->created[] = $user;

        return $user;
    }

    private function issueVerificationToken(User $user, string $address, string $token): void
    {
        $tokens = $this->kernel->getContainer()->get('oauth.acceptance.email_verification_tokens');
        self::assertInstanceOf(EmailVerificationTokenRepositoryInterface::class, $tokens);
        $tokens->issue($user->getId(), new Email($address), $token, new \DateTimeImmutable('+1 hour'));
    }

    private function issueResetToken(User $user, string $token): void
    {
        $tokens = $this->kernel->getContainer()->get('oauth.acceptance.password_reset_tokens');
        self::assertInstanceOf(PasswordResetTokenRepositoryInterface::class, $tokens);
        $tokens->issue($user->getId(), $token, new \DateTimeImmutable('+1 hour'));
    }

    /** Holds the address as the user's pending change, with the token its link would carry. */
    private function requestEmailChange(User $user, string $address, string $token): void
    {
        $stored = $this->users()->findByUuid($user->getId());
        self::assertInstanceOf(User::class, $stored);
        $stored->requestEmailChange(new Email($address));
        // Saving a new pending address revokes the user's verification tokens, so the token follows.
        $this->users()->save($stored);
        $this->issueVerificationToken($user, $address, $token);
    }

    private function stored(User $user): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM users WHERE id = ?', [$user->getId()->toString()]) !== false;
    }

    /** @return array{email: string|null, pending_email: string|null, email_verified_at: string|null, password: string} */
    private function storedUser(User $user): array
    {
        $stored = $this->connection->fetchAssociative(
            'SELECT email, pending_email, email_verified_at, password FROM users WHERE id = ?',
            [$user->getId()->toString()],
        );
        self::assertIsArray($stored);

        /** @var array{email: string|null, pending_email: string|null, email_verified_at: string|null, password: string} $stored */
        return $stored;
    }

    /** @return list<string> the address of the user's outstanding verification token, if any */
    private function verificationTokenAddresses(User $user): array
    {
        /** @var list<string> */
        return $this->connection->fetchFirstColumn('SELECT email FROM email_verification_tokens WHERE user_id = ?', [$user->getId()->toString()]);
    }
}
