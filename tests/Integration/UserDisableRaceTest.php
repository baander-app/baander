<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\RefreshTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Auth\OAuthRevocationRace;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A disable keeps what another change committed while the disable waited on the user's row lock,
 * and answers with the user as it then stands: it disables the user as read under the lock, not
 * as its lookup read them before. The guest expiry reads the user again under the lock to check
 * the expiry, so saving the lookup's copy there writes the older name back over the newer one.
 *
 * The test process renames an expired guest in an open transaction while a child process disables
 * the guest over its own PostgreSQL session. The child reads the guest, then waits on the rename's
 * row lock, which pg_locks shows, and the rename commits. The production handler and user
 * repository run over the production mapping in a disposable schema.
 */
final class UserDisableRaceTest extends TestCase
{
    private const string EMAIL = 'guest@baander.app';
    private const string RENAMED = 'Renamed while the disable waited';

    private Connection $writer;
    private Connection $observer;
    private EntityManager $manager;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'user_disable_race_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = OAuthRevocationRace::connect('public');
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE EXTENSION IF NOT EXISTS citext');
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->writer = OAuthRevocationRace::connect($this->schema);
        $this->manager = OAuthRevocationRace::entityManager($this->writer);
        // The disable revokes the user's tokens, so their tables exist.
        (new SchemaTool($this->manager))->createSchema(array_map(
            $this->manager->getClassMetadata(...),
            [UserEntity::class, ClientEntity::class, AccessTokenEntity::class, RefreshTokenEntity::class],
        ));

        $guest = new UserEntity(new PublicId(), 'Guest', self::EMAIL, 'hashed');
        $guest->setGuest(true, new \DateTimeImmutable('-1 minute'));
        $this->manager->persist($guest);
        $this->manager->flush();
        $this->manager->clear();
    }

    protected function tearDown(): void
    {
        if (isset($this->writer)) {
            while ($this->writer->isTransactionActive()) {
                $this->writer->rollBack();
            }
            $this->writer->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function disables(): iterable
    {
        yield 'the guest expiry' => ['guest-expiry'];
        yield 'an administrator' => ['administrator'];
    }

    #[DataProvider('disables')]
    public function testARenameCommittedWhileTheDisableWaitedOnTheRowLockSurvivesTheDisable(string $disable): void
    {
        $this->writer->beginTransaction();
        $this->writer->executeStatement('UPDATE users SET name = ? WHERE email = ?', [self::RENAMED, self::EMAIL]);
        $child = $this->start($disable);
        $this->awaitRowLockWait($child);
        $this->writer->commit();
        $answered = $this->finish($child);

        self::assertSame(['name' => self::RENAMED, 'disabled' => true], $this->stored());
        self::assertSame(['name' => self::RENAMED, 'disabled' => true], $answered, 'The disable answers with the user it disabled.');
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function start(string $disable): array
    {
        $application = 'user_disable_race_' . (random_bytes(6) |> bin2hex(...));
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Auth/user-disable.php', $this->schema, $application, self::EMAIL, $disable],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'output' => $output, 'application' => $application];
    }

    /** @param array{process: resource, output: resource, application: string} $child */
    private function awaitRowLockWait(array $child): void
    {
        $deadline = microtime(true) + 5;
        while (true) {
            $this->observer->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
            $waiting = $this->observer->fetchOne(
                'SELECT 1 FROM pg_stat_activity activity JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted'
                . " WHERE activity.application_name = ? AND waiting.locktype IN ('transactionid', 'tuple')",
                [$child['application']],
            );
            if ($waiting !== false) {
                return;
            }
            if (microtime(true) > $deadline || !proc_get_status($child['process'])['running']) {
                rewind($child['output']);
                self::fail('The disable must wait on the user\'s row lock: ' . stream_get_contents($child['output']));
            }
            usleep(1000);
        }
    }

    /**
     * @param array{process: resource, output: resource, application: string} $child
     *
     * @return array<string, mixed>
     */
    private function finish(array $child): array
    {
        $deadline = microtime(true) + 10;
        while (proc_get_status($child['process'])['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($child['process'], 9);
                self::fail('The disable did not finish after the rename committed.');
            }
            usleep(1000);
        }
        rewind($child['output']);
        $result = (string) stream_get_contents($child['output']);
        fclose($child['output']);
        self::assertSame(0, proc_close($child['process']), $result);

        $decoded = json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array{name: string, disabled: bool} */
    private function stored(): array
    {
        $row = $this->observer->fetchAssociative('SELECT name, disabled FROM users WHERE email = ?', [self::EMAIL]);
        self::assertIsArray($row);
        self::assertIsString($row['name']);
        self::assertIsBool($row['disabled']);

        return ['name' => $row['name'], 'disabled' => $row['disabled']];
    }
}
