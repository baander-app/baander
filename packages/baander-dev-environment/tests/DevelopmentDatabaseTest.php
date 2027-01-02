<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Tests\Tooling\Support\DevDataTestCase;
use Baander\DevEnvironment\Runtime\Database;
use Baander\DevEnvironment\Tests\Support\DeadlineSpy;
use Baander\DevEnvironment\WorkflowError;
use Baander\Filesystem\AtomicFile;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\Containers\Docker\Target;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class DevelopmentDatabaseTest extends DevDataTestCase
{
    /** @param array<string,mixed> $catalog
     * @param array<string,mixed> $flags
     */
    private function resourceDatabase(array $catalog, array $flags = []): Database
    {
        $configuration = $this->root . '/database-fixture.json';
        AtomicFile::writeJson($configuration, ['root' => $this->root, 'catalog' => $catalog, ...$flags]);
        $executable = $this->root . '/database-docker';
        file_put_contents($executable, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], "
            . var_export($configuration, true) . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire "
            . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/development-database-docker.php', true) . ";\n");
        chmod($executable, 0700);
        $this->instance['docker'] = new Target($executable, 'unix:///tmp/baander.app-database-fixture.sock', 'daemon', null, null)->toArray();
        $environmentPath = $this->store->directory('persistent') . '/env.json';
        if (!is_file($environmentPath)) {
            AtomicFile::writeJson($environmentPath, ['DB_USERNAME' => 'baander', 'DB_DATABASE' => 'baander',
                'DB_PASSWORD' => 'private-password', 'APP_SECRET' => 'private-secret']);
        }
        return new Database($this->store, new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean())));
    }

    /** @return list<list<string>> */
    private function resourceCommands(): array
    {
        return array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->root . '/database-calls.jsonl', FILE_IGNORE_NEW_LINES),
        );
    }

    public function testEmptyCatalogCanInitializeWithoutApplicationKernel(): void
    {
        $runner = $this->catalogRunner(['versions' => [], 'objects' => [], 'server_version' => 180004]);
        $catalog = new Database($this->store, $runner)->inspect($this->instance, $this->release);
        self::assertTrue($catalog['fresh']);
        self::assertCount(2, $catalog['pending']);
        self::assertStringNotContainsString('bin/console', json_encode($runner->calls, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('BEGIN READ ONLY;', $runner->calls[2]['input']);
        self::assertStringContainsString("statement_timeout = '15s'", $runner->calls[2]['input']);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidCatalogs(): iterable
    {
        yield 'populated unversioned' => [['versions' => [], 'objects' => ['public.users']], 'unversioned'];
        yield 'former' => [['versions' => ['DoctrineMigrations\\Version20240101000000']], 'migration history'];
        yield 'hole' => [['versions' => ['DoctrineMigrations\\Version20261017130000']], 'migration history'];
        yield 'ahead' => [
            ['versions' => [
                'DoctrineMigrations\\Version20261017000000',
                'DoctrineMigrations\\Version20261017130000',
                'DoctrineMigrations\\Version20270101000000',
            ]],
            'migration history',
        ];
        yield 'malformed' => [['versions' => [17]], 'Malformed'];
    }

    /** @param array<string,mixed> $catalog */
    #[DataProvider('invalidCatalogs')]
    public function testInvalidMigrationHistoryIsRefused(array $catalog, string $message): void
    {
        $this->expectExceptionMessage($message);
        new Database($this->store, $this->catalogRunner($catalog))->inspect($this->instance, $this->release);
    }

    /** As after a rebase of the worktree. Only a migration that the release does not have stops a preview. */
    public function testAPreviewTakesAMigrationThatCameInBeforeAnAppliedOne(): void
    {
        $this->instance['kind'] = 'preview';
        $catalog = ['versions' => ['DoctrineMigrations\\Version20261017130000'], 'objects' => ['public.users']];
        $result = new Database($this->store, $this->catalogRunner($catalog))->inspect($this->instance, $this->release);
        self::assertSame(['DoctrineMigrations\\Version20261017000000'], $result['pending']);
        self::assertSame(['Version20261017130000.php'], array_keys($result['migration_hashes']));
        $catalog['versions'][] = 'DoctrineMigrations\\Version20270101000000';
        $this->expectExceptionMessage('migration history');
        new Database($this->store, $this->catalogRunner($catalog))->inspect($this->instance, $this->release);
    }

    public function testValidPrefixReportsPendingAndAppliedHashes(): void
    {
        $catalog = ['versions' => ['DoctrineMigrations\\Version20261017000000'], 'objects' => ['public.users']];
        $result = new Database($this->store, $this->catalogRunner($catalog))->inspect($this->instance, $this->release);
        self::assertFalse($result['fresh']);
        self::assertSame(['DoctrineMigrations\\Version20261017130000'], $result['pending']);
        self::assertSame(['Version20261017000000.php' => hash('xxh3', '<?php')], $result['migration_hashes']);
        $this->instance['migration_hashes'] = $result['migration_hashes'];
        new Database($this->store, $this->catalogRunner($catalog))->inspect($this->instance, $this->release);
        file_put_contents($this->release['source'] . '/migrations/Version20261017000000.php', '<?php // edited after it was applied');
        $this->expectExceptionMessage('An applied migration changed');
        new Database($this->store, $this->catalogRunner($catalog))->inspect($this->instance, $this->release);
    }

    public function testMalformedInventoryFailsBeforeDocker(): void
    {
        file_put_contents($this->release['source'] . '/migrations/Versioninvalid.php', '<?php');
        $runner = $this->catalogRunner([]);
        try {
            new Database($this->store, $runner)->inspect($this->instance, $this->release);
            self::fail('Malformed inventory accepted');
        } catch (WorkflowError) {
            self::assertSame([], $runner->calls);
        }
    }

    public function testCheckpointRequiresQuiescence(): void
    {
        $this->expectExceptionMessage('writers');
        new Database($this->store, $this->catalogRunner([]))->checkpoint($this->instance, $this->release);
    }

    public function testMigrationFailureDurablyRecordsBoundaryAndBlocksRecovery(): void
    {
        $store = $this->store;
        $database = $this->resourceDatabase(['versions' => ['DoctrineMigrations\\Version20261017000000', 'DoctrineMigrations\\Version20261017130000']], ['attachedFailure' => true]);
        try {
            $database->migrate($this->instance + ['writers_stopped' => true, 'release' => ['revision' => 'old']], $this->release);
            self::fail('Unconfirmed migration accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('fixture migration failed after an earlier commit', $error->getMessage());
            self::assertSame(17, $error->getCode());
        }
        $saved = $store->load('persistent');
        self::assertSame('blocked', $saved['phase']);
        self::assertSame('old', $saved['release']['revision']);
        self::assertStringNotContainsString('ready', $saved['failure']);
    }

    /** The budget of an update, which builds its images too, would roll a long migration back. */
    public function testOnlyTheMigrationRunsOutsideTheBudgetOfTheUpdate(): void
    {
        $this->resourceDatabase(['versions' => ['DoctrineMigrations\\Version20261017000000', 'DoctrineMigrations\\Version20261017130000']]);
        $executor = new DeadlineSpy();
        $notices = [];
        $database = new Database($this->store, $executor, notice: static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        $database->migrate($this->instance + ['writers_stopped' => true], $this->release);

        self::assertSame([], DeadlineSpy::naming($executor->exempt, 'psql'), 'The checks around the migration keep the budget.');
        self::assertNotSame([], DeadlineSpy::naming($executor->covered, 'psql'));
        [$migration] = DeadlineSpy::naming($executor->exempt, '--attach');
        self::assertNull($migration->timeout);
        self::assertNotNull($migration->watch);
        ($migration->watch->look)(60.0);
        self::assertStringStartsWith('The database migrations have run for 1 minute. ', $notices[0]);
        $created = array_find($this->resourceCommands(), static fn(array $arguments): bool => $arguments[0] === 'create');
        self::assertContains('--env=PGAPPNAME', $created);
    }

    /** A rehearsal that the budget stops would keep the same migrations from ever running. */
    public function testTheCheckpointAndTheRehearsalRunOutsideTheBudgetAndReportTheirProgress(): void
    {
        $this->instance['writers_stopped'] = true;
        $this->resourceDatabase(['versions' => [], 'objects' => []]);
        $executor = new DeadlineSpy();
        $notices = [];
        $database = new Database($this->store, $executor, notice: static function (string $line) use (&$notices): void {
            $notices[] = $line;
        });
        $checkpoint = $database->checkpoint($this->instance, $this->release);
        $steps = [...DeadlineSpy::naming($executor->exempt, 'pg_dump'), ...DeadlineSpy::naming($executor->exempt, '--attach')];
        self::assertCount(7, $steps, 'The database and six volumes.');

        $executor->exempt = [];
        $database->rehearse($this->instance, $this->release, $checkpoint);
        $rehearsals = DeadlineSpy::naming($executor->exempt, '--attach');
        self::assertCount(2, $rehearsals);
        self::assertSame([], $executor->covered);

        foreach ([...$steps, ...DeadlineSpy::naming($executor->exempt, 'pg_restore'), $rehearsals[1]] as $step) {
            self::assertNull($step->timeout);
            self::assertNotNull($step->watch);
            ($step->watch->look)(180.0);
        }
        self::assertSame('The database dump for the checkpoint has run for 3 minutes.', $notices[0]);
        self::assertSame('The checkpoint of the files in redis has run for 3 minutes.', $notices[1]);
        self::assertSame('The restore of the database for the rehearsal has run for 3 minutes.', $notices[7]);
        self::assertStringStartsWith('The rehearsal of the database migrations has run for 3 minutes. ', $notices[8]);
        // It looks at the copy, where the rehearsal runs, and not at the instance's database.
        [$query] = DeadlineSpy::naming($executor->covered, 'psql');
        self::assertStringContainsString(' baander-rehearsal-', implode(' ', $query->argv));
    }

    public function testPendingMigrationRequiresVerifiedMatchingRehearsal(): void
    {
        $this->instance['writers_stopped'] = true;
        $this->expectExceptionMessage('verified isolated restore');
        new Database($this->store, $this->catalogRunner(['versions' => ['DoctrineMigrations\\Version20261017000000']]))->migrate($this->instance, $this->release, ['verified' => true, 'target_revision' => 'different']);
    }

    public function testCheckpointTransfersArchivesThroughDockerAndStopsRedisBeforeCopy(): void
    {
        $this->instance['writers_stopped'] = true;
        AtomicFile::writeJson($this->store->directory('persistent') . '/env.json', ['APP_SECRET' => 'fixture']);
        $database = $this->resourceDatabase(['versions' => [], 'objects' => []]);
        $checkpoint = $database->checkpoint($this->instance, $this->release);
        self::assertFalse($checkpoint['verified']);
        self::assertCount(6, $checkpoint['state']);
        self::assertSame(hash('xxh3', 'archive'), $checkpoint['archive_xxh3']);
        $stopped = false;
        foreach ($this->resourceCommands() as $arguments) {
            if (in_array('stop', $arguments, true)) {
                $stopped = true;
            }
            if (in_array('create', $arguments, true)) {
                self::assertTrue($stopped);
            }
            self::assertStringNotContainsString('type=bind,src=' . $checkpoint['directory'], implode(' ', $arguments));
        }
        self::assertFileDoesNotExist($this->store->directory('persistent') . '/checkpoint-resources.json');
        self::assertSame([], glob($this->root . '/docker-resources/*.json'));
        self::assertSame(0600, fileperms($checkpoint['directory'] . '/database.dump') & 0777);
    }

    private const string POOLER_COLUMNS = 'type|user|database|replication|state|addr|port|local_addr|local_port|connect_time|request_time|wait|wait_us|close_needed|ptr|link|remote_pid|tls|application_name|prepared_statements|id';

    /** @param list<array{string,string,string}> $clients database, state and server process
     * @param list<array{string,string,string}> $servers
     */
    private function poolerDatabase(array $clients, array $servers, int $writers = 0): Database
    {
        $compose = $this->root . '/pooler-compose.json';
        AtomicFile::writeJson($compose, ['services' => ['postgres' => [], 'pooler' => []]]);
        $this->instance['compose_file'] = $compose;
        $this->instance['writers_stopped'] = true;
        $row = static fn(string $type, string $database, string $state, string $pid): string => $type . '|baander|' . $database . '|none|' . $state . '|172.21.0.3|6432|172.21.0.2|5432|2026-11-03 18:44:11 UTC|2026-11-03 18:44:11 UTC|0|0|0|0x1||' . $pid . '||psql|0|1';
        $output = implode("\n", [self::POOLER_COLUMNS, $row('C', 'pgbouncer', 'active', ''), ...array_map(static fn(array $client): string => $row('C', ...$client), $clients),
            self::POOLER_COLUMNS, ...array_map(static fn(array $server): string => $row('S', ...$server), $servers)]) . "\n";
        return $this->resourceDatabase(['versions' => [], 'objects' => []], ['pooler' => $output, 'writers' => $writers]);
    }

    public function testAClientOnThePoolerBlocksACheckpoint(): void
    {
        foreach (['baander', 'baander_worker', 'baander_control'] as $alias) {
            $database = $this->poolerDatabase([[$alias, 'idle', '']], [['baander', 'idle', '136']]);
            try {
                $database->checkpoint($this->instance, $this->release);
                self::fail('A connected pooler client did not block the checkpoint.');
            } catch (WorkflowError $error) {
                self::assertStringContainsString('Unaccounted pooler clients prevent a quiescent checkpoint.', $error->getMessage());
            }
            self::assertStringNotContainsString('pg_stat_activity', (string) @file_get_contents($this->root . '/database-sql.log'));
        }
    }

    public function testIdlePoolerServerConnectionsAloneDoNotBlockACheckpoint(): void
    {
        $database = $this->poolerDatabase([], [['baander', 'idle', '136'], ['baander_control', 'used', '137'], ['baander', 'active', '138']]);
        $checkpoint = $database->checkpoint($this->instance, $this->release);
        self::assertFalse($checkpoint['verified']);
        $sql = (string) file_get_contents($this->root . '/database-sql.log');
        self::assertStringContainsString("backend_type='client backend' AND NOT (state='idle' AND pid = ANY ('{136,137}'::int[]))", $sql);
        $pooler = array_values(array_filter($this->resourceCommands(), static fn(array $arguments): bool => str_contains(implode(' ', $arguments), 'SHOW CLIENTS')));
        self::assertCount(1, $pooler);
        self::assertStringContainsString('-h pooler -p 6432 -U "$POSTGRES_USER" -d pgbouncer', implode(' ', $pooler[0]));
    }

    public function testRemainingDatabaseWritersStillBlockACheckpointBehindThePooler(): void
    {
        $database = $this->poolerDatabase([], [['baander', 'idle', '136']], writers: 1);
        $this->expectExceptionMessage('Unaccounted database writers prevent a quiescent checkpoint.');
        $database->checkpoint($this->instance, $this->release);
    }

    public function testRehearsalRefusesChangedArchiveBeforeCreatingResources(): void
    {
        file_put_contents($this->root . '/database.dump', 'changed');
        $runner = $this->catalogRunner([]);
        $this->expectExceptionMessage('archive changed');
        new Database($this->store, $runner)->rehearse(
            $this->instance,
            $this->release,
            ['directory' => $this->root, 'archive_xxh3' => hash('xxh3', 'original')],
        );
    }

    /** @param array<string,mixed> $checkpoint */
    private function rehearsalRefusal(Database $database, array $checkpoint): string
    {
        try {
            $database->rehearse($this->instance, array_replace($this->release, ['revision' => 'another-target']), $checkpoint);
        } catch (WorkflowError $error) {
            return $error->getMessage();
        }
        self::fail('The rehearsal ran a checkpoint of another target release.');
    }

    public function testTheRehearsalAcceptsOnlyTheArchiveItsCheckpointRecorded(): void
    {
        $this->instance['writers_stopped'] = true;
        $database = $this->resourceDatabase(['versions' => [], 'objects' => []]);
        $checkpoint = $database->checkpoint($this->instance, $this->release);
        $archive = $checkpoint['directory'] . '/database.dump';
        self::assertSame('Checkpoint belongs to a different target release.', $this->rehearsalRefusal($database, $checkpoint));
        $withoutDigest = array_diff_key($checkpoint, ['archive_xxh3' => true]);
        self::assertSame('Database archive changed after checkpoint creation.', $this->rehearsalRefusal($database, $withoutDigest));
        file_put_contents($archive, 'changed', FILE_APPEND);
        self::assertSame('Database archive changed after checkpoint creation.', $this->rehearsalRefusal($database, $checkpoint));
    }

    public function testUnresolvedCheckpointReceiptBlocksBeforeAnotherCheckpoint(): void
    {
        $path = $this->store->directory('persistent') . '/checkpoint-resources.json';
        AtomicFile::write($path, 'retained unresolved receipt');
        $runner = $this->catalogRunner([]);
        try {
            new Database($this->store, $runner)->checkpoint($this->instance + ['writers_stopped' => true], $this->release);
            self::fail('A new checkpoint bypassed unresolved resource ownership.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString($path, $error->getMessage());
            self::assertSame('retained unresolved receipt', file_get_contents($path));
            self::assertSame([], $runner->calls);
        }
    }

    public function testUnresolvedRehearsalReceiptBlocksBeforeAnyDockerOperation(): void
    {
        $path = $this->root . '/rehearsal-resources.json';
        AtomicFile::write($path, 'retained unresolved receipt');
        $runner = $this->catalogRunner([]);
        try {
            new Database($this->store, $runner)->rehearse($this->instance, $this->release, ['directory' => $this->root]);
            self::fail('A new rehearsal bypassed unresolved resource ownership.');
        } catch (WorkflowError $error) {
            self::assertStringContainsString($path, $error->getMessage());
            self::assertSame('retained unresolved receipt', file_get_contents($path));
            self::assertSame([], $runner->calls);
        }
    }

    public function testUnresolvedRehearsalCleanupRetainsArchivesAndBlocksVerification(): void
    {
        AtomicFile::write($this->root . '/database.dump', 'retained-database-archive');
        AtomicFile::write($this->root . '/secrets.tar', 'retained-secrets-archive');
        $catalog = ['versions' => [], 'objects' => [], 'extensions' => [], 'owner' => 'baander'];
        $database = $this->resourceDatabase($catalog);
        touch($this->root . '/deny-removal');
        try {
            $database->rehearse($this->instance, $this->release, ['directory' => $this->root,
                'archive_xxh3' => hash('xxh3', 'retained-database-archive'), 'target_revision' => 'target',
                'postgres_image' => 'saved-postgres', 'catalog' => $catalog]);
            self::fail('Unresolved cleanup was accepted as verified rehearsal.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('fixture removal denied', $error->getMessage());
        }
        self::assertFileExists($this->root . '/rehearsal-resources.json');
        self::assertFileDoesNotExist($this->root . '/checkpoint.json');
        self::assertSame('retained-database-archive', file_get_contents($this->root . '/database.dump'));
        self::assertSame('retained-secrets-archive', file_get_contents($this->root . '/secrets.tar'));
        $remaining = array_map(AtomicFile::readJson(...), glob($this->root . '/docker-resources/*.json'));
        self::assertFalse(array_any($remaining, static fn(array $resource): bool => str_contains($resource['Name'], '-app-1')));
    }

    /** @return iterable<string,array{bool}> */
    public static function rehearsalOutcomes(): iterable
    {
        yield 'success twice' => [false];
        yield 'migration failure' => [true];
    }

    #[DataProvider('rehearsalOutcomes')]
    public function testIsolatedRehearsalUsesDockerArchivesAndCleansOwnedResources(bool $failure): void
    {
        file_put_contents($this->root . '/database.dump', 'database-archive');
        file_put_contents($this->root . '/secrets.tar', 'secrets-archive');
        AtomicFile::writeJson(
            $this->store->directory('persistent') . '/env.json',
            [
                'DB_USERNAME' => 'baander',
                'DB_DATABASE' => 'baander',
                'DB_PASSWORD' => 'private-password',
                'APP_SECRET' => 'private-secret',
            ],
        );
        $catalog = ['versions' => [], 'objects' => [], 'extensions' => ['plpgsql' => '1.0'], 'owner' => 'baander'];
        $checkpoint = [
            'directory' => $this->root,
            'archive_xxh3' => hash('xxh3', 'database-archive'),
            'target_revision' => 'target',
            'postgres_image' => 'recorded-postgres',
            'catalog' => $catalog,
        ];
        $database = $this->resourceDatabase($catalog, ['migrationFailure' => $failure, 'requireRehearsalCredentials' => true]);
        try {
            $result = $database->rehearse($this->instance, $this->release, $checkpoint);
            self::assertFalse($failure, 'Failed migration was accepted');
            self::assertTrue($result['verified']);
            self::assertTrue(AtomicFile::readJson($this->root . '/checkpoint.json')['verified']);
        } catch (WorkflowError $error) {
            self::assertTrue($failure);
            self::assertStringContainsString('Isolated migration rehearsal failed', $error->getMessage());
            self::assertFileDoesNotExist($this->root . '/checkpoint.json');
        }
        $creates = array_values(array_filter(
            $this->resourceCommands(),
            static fn(array $arguments): bool => in_array('create', $arguments, true) && in_array('doctrine:migrations:migrate', $arguments, true),
        ));
        self::assertCount($failure ? 1 : 2, $creates);
        foreach ($creates as $arguments) {
            self::assertNotContains('--mount', $arguments);
            foreach (['REDIS_PASSWORD', 'REDIS_URL', 'DATABASE_CONTROL_URL'] as $variable) {
                self::assertContains($variable, $arguments);
            }
            self::assertStringNotContainsString('private-password', implode(' ', $arguments));
            self::assertStringNotContainsString('private-secret', implode(' ', $arguments));
        }
        self::assertSame([], glob($this->root . '/docker-resources/*.json'));
        self::assertSame([], glob($this->root . '/rehearsal-*.json'));
        self::assertTrue(array_any($this->resourceCommands(), static fn(array $arguments): bool => array_slice($arguments, 0, 2) === ['network', 'rm']));
    }
}
