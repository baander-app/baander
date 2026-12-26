<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Application\Command\User\DeleteUserCommand;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use PHPUnit\Framework\TestCase;

/**
 * PostgreSQL ends an account deletion that deadlocks with a write of the member's own, and the
 * deletion runs again, with the production container's transaction and entity manager.
 */
final class AccountDeletionRetryTest extends TestCase
{
    use SessionRequestRaces;

    /**
     * Locks the account as a foreign key's check does, once another session waits for this
     * transaction. PostgreSQL ends the session whose deadlock_timeout first finds the cycle, so the
     * pause, well below that second, makes it the one that waited first.
     */
    private const string CLOSE_THE_CYCLE = <<<'SQL'
        DO $$
        BEGIN
            FOR attempt IN 1..2000 LOOP
                EXIT WHEN EXISTS (
                    SELECT 1 FROM pg_locks
                    WHERE locktype = 'transactionid' AND NOT granted AND transactionid = CAST(pg_current_xact_id() AS xid)
                );
                PERFORM pg_sleep(0.01);
            END LOOP;
            PERFORM pg_sleep(0.3);
            PERFORM 1 FROM users WHERE id = '%s' FOR KEY SHARE;
            IF NOT FOUND THEN
                RAISE EXCEPTION 'The deletion committed, so it did not deadlock.';
            END IF;
        END
        $$
        SQL;

    private ?User $member = null;

    /** @var array{process: resource, output: resource}|null */
    private ?array $child = null;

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
        if ($this->child !== null && is_resource($this->child['process'])) {
            proc_terminate($this->child['process'], 9);
            proc_close($this->child['process']);
        }
        if ($this->member !== null) {
            $this->observer()->executeStatement('DELETE FROM users WHERE id = ?', [$this->member->getId()->toString()]);
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    public function testADeletionThatDeadlocksWithAWriteOfTheMembersOwnRunsAgain(): void
    {
        $member = $this->member();
        $device = Uuid::v7()->toString();
        $this->observer()->executeStatement(
            'INSERT INTO devices (id, user_id, device_id, name, created_at, public_id) VALUES (?, ?, ?, ?, now(), ?)',
            [$device, $member, Uuid::v4()->toString(), 'Phone', new PublicId()->toString()],
        );
        $this->holdUntilTheDeletionWaits([
            "UPDATE devices SET name = 'Renamed' WHERE id = '{$device}'",
            sprintf(self::CLOSE_THE_CYCLE, $member),
        ]);

        $this->bus()->dispatch(new DeleteUserCommand((string) $this->member?->getEmail()));

        self::assertSame(['done' => true], $this->childResult());
        self::assertFalse($this->observer()->fetchOne('SELECT 1 FROM users WHERE id = ?', [$member]), 'The deletion commits.');
        self::assertFalse($this->observer()->fetchOne('SELECT 1 FROM devices WHERE id = ?', [$device]));
    }

    private function member(): string
    {
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $email = new Email('deleted-again-' . (random_bytes(8) |> bin2hex(...)) . '@baander.app');
        $this->member = User::createByOperator($email, 'unused-password', 'Member', ['ROLE_USER']);
        $users->save($this->member);

        return $this->member->getId()->toString();
    }

    /** @param list<string> $statements */
    private function holdUntilTheDeletionWaits(array $statements): void
    {
        $application = 'deletion_retry_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Shared/lock-wait-child.php', 'public', $application, json_encode($statements, JSON_THROW_ON_ERROR)],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        $this->child = ['process' => $process, 'output' => $output];

        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while ($this->observer()->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'PgSleep'", [$application]) === false) {
            self::assertTrue(proc_get_status($process)['running'] && microtime(true) < $deadline, 'The child must hold the device: ' . $this->childOutput());
            usleep(5000);
        }
    }

    /** @return array<string, mixed> */
    private function childResult(): array
    {
        self::assertNotNull($this->child);
        $exit = proc_close($this->child['process']);
        self::assertSame(0, $exit, $this->childOutput());

        return json_decode($this->childOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function childOutput(): string
    {
        rewind($this->child['output'] ?? throw new \LogicException('No child was started.'));

        return (string) stream_get_contents($this->child['output']);
    }
}
