<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\DevQualification\Acceptance\DatabaseDrill;
use Baander\DevQualification\Acceptance\DatabaseDrillExecutor;
use Baander\DevQualification\Acceptance\Support;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Tests\Tooling\Support\DevDataRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseDrillTest extends TestCase
{
    private const string PSQL = 'export PGPASSWORD="$POSTGRES_PASSWORD"; exec psql -X -qAt --set=ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"';

    private static function docker(DevDataRunner $runner): Client
    {
        return new Client($runner, new Target('/docker', 'unix:///baander.app/docker.sock', 'drill-daemon', null, null), []);
    }

    public function testACheckFailsWithItsOwnMessageOrTheDrillDefault(): void
    {
        DatabaseDrill::check(true, 'never raised');
        try {
            DatabaseDrill::check(false);
            self::fail('A failed check passed.');
        } catch (RuntimeException $error) {
            self::assertSame('Database drill assertion failed.', $error->getMessage());
        }
        $this->expectExceptionObject(new RuntimeException('Redis persistence must use its mounted volume'));
        DatabaseDrill::check(false, 'Redis persistence must use its mounted volume');
    }

    public function testTheTargetAddsOnePendingMigrationAfterASingleInstalledOne(): void
    {
        $root = sys_get_temp_dir() . '/baander-drill-target-' . bin2hex(random_bytes(8));
        mkdir($root . '/installed', 0700, true);
        try {
            file_put_contents($root . '/installed/Version20261223210000.php', '<?php // installed');

            $pending = DatabaseDrill::targetMigrations($root . '/installed', $root . '/target');

            self::assertSame([$root . '/target/Version20261223210000.php', $pending], glob($root . '/target/*'));
            self::assertStringEqualsFile($root . '/target/Version20261223210000.php', '<?php // installed');
            $class = 'DoctrineMigrations\\' . basename($pending, '.php');
            self::assertStringContainsString('final class ' . basename($pending, '.php') . ' extends', (string) file_get_contents($pending));
            self::assertGreaterThan('DoctrineMigrations\\Version20261223210000', $class);
            self::assertNotFalse(token_get_all((string) file_get_contents($pending), TOKEN_PARSE));
        } finally {
            Support::removeTree($root);
        }
    }

    public function testEmptyOutputHasNoLines(): void
    {
        self::assertSame([], DatabaseDrill::lines(''));
        self::assertSame(['appendonly', 'yes'], DatabaseDrill::lines("appendonly\nyes"));
        self::assertSame(['dir', ''], DatabaseDrill::lines("dir\n"));
    }

    public function testTheKeptServicesDependOnlyOnEachOther(): void
    {
        $agent = ['condition' => 'service_started'];
        $healthy = ['condition' => 'service_healthy'];
        $services = [
            'app' => ['image' => 'app', 'depends_on' => ['postgres' => $healthy]],
            'postgres' => ['image' => 'postgres', 'depends_on' => ['log-agent' => $agent]],
            'redis' => ['image' => 'redis', 'depends_on' => ['log-agent' => $agent, 'postgres' => $healthy]],
            'log-agent' => ['image' => 'agent'],
        ];

        self::assertSame([
            'postgres' => ['image' => 'postgres'],
            'redis' => ['image' => 'redis', 'depends_on' => ['postgres' => $healthy]],
        ], DatabaseDrill::services($services, ['redis', 'postgres']));
    }

    public function testSqlRunsPsqlInTheContainerWithTheStatementOnStandardInput(): void
    {
        $runner = new DevDataRunner(static fn(): string => " 1\n");

        self::assertSame('1', DatabaseDrill::sql(self::docker($runner), 'drill-postgres', 'SELECT 1'));
        self::assertSame(['exec', '-i', 'drill-postgres', '/bin/sh', '-ec', self::PSQL], array_slice($runner->calls[0]['arguments'], -6));
        self::assertSame('SELECT 1', $runner->calls[0]['input']);
    }

    public function testRedisPassesItsArgumentsAfterTheScriptName(): void
    {
        $runner = new DevDataRunner(static fn(): string => "queue-payload\n");

        self::assertSame('queue-payload', DatabaseDrill::redis(self::docker($runner), 'drill-redis', 'GET', 'checkpoint:durable'));
        self::assertSame(
            ['exec', 'drill-redis', '/bin/sh', '-ec', 'export REDISCLI_AUTH="$REDIS_PASSWORD"; exec redis-cli --raw "$@"', 'redis-check', 'GET', 'checkpoint:durable'],
            array_slice($runner->calls[0]['arguments'], -8),
        );
    }

    public function testAFailedCommandLeavesOnlyARedactedDiagnostic(): void
    {
        $runner = new DevDataRunner(static fn(): ProcessResult => new ProcessResult(3, null, false, false, 'out drill-secret', 'err drill-secret', 0));
        $executor = new DatabaseDrillExecutor($runner);
        $executor->privateValues = ['drill-secret', ''];
        try {
            $executor->run(new ProcessSpec(['/docker', 'exec', 'drill-postgres']), new CompletionPolicy([0]));
            self::fail('A failed command passed.');
        } catch (CommandFailure $failure) {
            self::assertSame(3, $failure->getCode());
            self::assertSame(['out [redacted]', 'err [redacted]'], [$failure->result?->stdout, $failure->result?->stderr]);
            self::assertMatchesRegularExpression('/^Disposable database drill command failed; sanitized diagnostic: (\S+\/failure\.log)$/D', $failure->getMessage());
            $log = substr($failure->getMessage(), (int) strrpos($failure->getMessage(), ' ') + 1);
            try {
                self::assertStringContainsString("out [redacted]\nerr [redacted]", (string) file_get_contents($log));
                self::assertStringNotContainsString('drill-secret', (string) file_get_contents($log));
            } finally {
                Support::removeTree(dirname($log));
            }
        }
    }

    public function testEachRehearsalApplicationMustLeaveEveryCheckoutMigration(): void
    {
        $runner = new DevDataRunner(static fn(array $arguments): string => in_array('-i', $arguments, true) ? "V1\nV2\n" : '');
        $executor = new DatabaseDrillExecutor($runner);
        $executor->docker = self::docker($runner);
        $executor->expectedVersions = ['V1', 'V2'];

        $executor->run(new ProcessSpec(['/docker', 'start', '--attach', 'baander-dev-database-1-extract-redis']));
        self::assertCount(1, $runner->calls);
        $executor->run(new ProcessSpec(['/docker', 'start', '--attach', 'baander-rehearsal-c0ffee-app-1']));
        self::assertSame([['V1', 'V2']], $executor->rehearsalVersions);
        self::assertSame(['exec', '-i', 'baander-rehearsal-c0ffee', '/bin/sh', '-ec', self::PSQL], array_slice($runner->calls[2]['arguments'], -6));
        self::assertSame('SELECT version FROM doctrine_migration_versions ORDER BY version', $runner->calls[2]['input']);

        $executor->expectedVersions = ['V1', 'V2', 'V3'];
        $this->expectExceptionObject(new RuntimeException('target migration was not applied in the isolated rehearsal'));
        $executor->run(new ProcessSpec(['/docker', 'start', '--attach', 'baander-rehearsal-c0ffee-app-2']));
    }
}
