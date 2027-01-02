<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Database;

use Baander\Containers\Docker\Client;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Deployment\Database\Pooler;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\RunningProcess;

/**
 * Baander's pooler in front of a PostgreSQL that is restarted, frozen and taken off the network,
 * as a client of each alias sees it. Every bound is the documented one plus the time a client
 * container takes to run psql. The limits one client asks for stay with that client.
 */
final class PoolerOutage
{
    private const string USER = 'baander';
    private const string CONTROL_USER = self::USER . Pooler::CONTROL_SUFFIX;
    /** Mixed case, which a deployment may use too, reaches PgBouncer's admin commands unchanged. */
    private const string DATABASE = 'Baander_Outage';
    private const string PASSWORD = '013fea06e80783d46de8a1782c1e6d0a';
    private const array POOLS = ['application' => 3, 'worker' => 1, 'control' => 2, 'direct' => 4];
    /** How PgBouncer ends the sessions of a killed alias, and refuses clients of a disabled one. */
    private const string ENDED = 'database removed';
    private const string REFUSED = 'is disabled';
    /** What `docker exec` and psql's own start add to a query on a busy host. */
    private const float CLIENT_SECONDS = 2;

    private readonly Client $docker;
    private readonly string $id;
    private readonly string $image;

    private function __construct(private readonly Runtime $runtime, private readonly ResourceLedger $resources)
    {
        $this->docker = $runtime->docker();
        $this->id = 'baander-pooler-outage-' . (random_bytes(6) |> bin2hex(...));
        $this->image = $runtime->image('postgres')->id;
    }

    public static function main(string $root): int
    {
        $runtime = new Runtime($root);
        try {
            $artifacts = Runtime::artifacts($root, 'pooler-outage', $runtime->environment);
            $resources = $runtime->resources($artifacts);
            $drill = new self($runtime, $resources);

            return $resources->scoped(fn(): int => $drill->run($artifacts), $runtime->configuration->budgets->seconds('cleanup'));
        } finally {
            $runtime->close();
        }
    }

    private function run(string $artifacts): int
    {
        try {
            $this->provision();
            $this->signIn();
            $this->limits();
            $this->crowd();
            $this->restart();
            $this->shortFreeze();
            $this->longFreeze();
            $this->vanish();
        } finally {
            $this->docker->run(['logs', $this->id . '-pooler'], check: false, logPath: $artifacts . '/pooler.log');
        }

        return 0;
    }

    private function signIn(): void
    {
        $this->expectAnswer('the application alias', $this->query(self::USER, 'SELECT 1'), 0);
        $this->expectAnswer('the worker alias', $this->queryAsWorker('SELECT 1'), 0);
        $this->expectAnswer('the control alias', $this->query(self::CONTROL_USER, 'SELECT 1'), 0);
        $refused = $this->query(self::USER, 'SELECT 1', 'not-the-password');
        Runtime::require(
            $refused->exitCode !== 0 && str_contains($refused->stderr, 'authentication failed'),
            'The pooler did not refuse a wrong password: ' . $refused->stderr,
        );
        self::report('a wrong password is refused', $refused);
    }

    private function restart(): void
    {
        $this->docker->run(['restart', '--timeout', '30', $this->id . '-postgres'], timeout: 60);
        $this->awaitPostgres();

        $this->expectAnswer('a query after a restart of PostgreSQL', $this->query(self::USER, 'SELECT 1'), 3);
    }

    /** The same server connection serves a client with limits and one without. */
    private function limits(): void
    {
        $limits = '-c statement_timeout=1000 -c lock_timeout=500';
        $this->expectFailure('a query longer than its client\'s limit', $this->query(self::USER, 'SELECT 1 FROM pg_sleep(3)', options: $limits), 1, 'statement timeout');
        $backend = trim($this->query(self::USER, 'SELECT pg_backend_pid()', options: $limits)->stdout);
        $this->expectAnswer(
            'the same query of a client without limits on that connection',
            $this->query(self::USER, "SELECT 1 FROM pg_sleep(3) WHERE pg_backend_pid() = {$backend} AND current_setting('lock_timeout') = '0'"),
            3,
        );
        $this->expectAnswer(
            'a query within the longer limit of its own transaction',
            $this->query(self::USER, "BEGIN; SET LOCAL statement_timeout = '5s'; SELECT 1 FROM pg_sleep(3); COMMIT", options: $limits),
            3,
        );
        $this->expectFailure('the next query of such a client', $this->query(self::USER, 'SELECT 1 FROM pg_sleep(3)', options: $limits), 1, 'statement timeout');
    }

    /** Web requests that wait for one lock take every server connection of their alias, and none of the worker pair's. */
    private function crowd(): void
    {
        $lock = 'SELECT 1 FROM (SELECT pg_advisory_xact_lock(1)) AS taken';
        $holder = $this->start(self::USER, 'BEGIN; ' . $lock . '; SELECT pg_sleep(13); COMMIT');
        $this->runtime->pause(.5);
        $waiting = array_map(fn(): RunningProcess => $this->start(self::USER, $lock), range(2, self::POOLS['application']));
        $this->runtime->pause(.5);
        $this->expectAnswer('the worker alias beside them', $this->queryAsWorker('SELECT 1'), 0);
        $this->expectFailure('one request more', $this->query(self::USER, 'SELECT 1'), 10, 'query_wait_timeout');
        array_walk($waiting, fn(RunningProcess $query) => $this->expectAnswer('a request that waited for the lock', $this->finish($query), 13));
        $this->finish($holder);
    }

    /** A freeze shorter than the pooler's patience ends nothing. */
    private function shortFreeze(): void
    {
        $running = $this->start(self::USER, 'SELECT 1 FROM pg_sleep(4)');
        $this->runtime->pause(1);
        $this->frozen(function (): void {
            $this->runtime->pause(6);
        });

        $this->expectAnswer('a query that ran through a freeze of 6 s', $this->runtime->executor->wait($running), 12);
    }

    private function longFreeze(): void
    {
        $running = $this->start(self::USER, 'SELECT 1 FROM pg_sleep(120)');
        $control = $this->start(self::CONTROL_USER, 'SELECT 1 FROM pg_sleep(120)');
        $this->runtime->pause(1);
        $this->frozen(function () use ($running, $control): void {
            $this->expectFailure('a query that ran when PostgreSQL froze', $this->finish($running), 25, self::ENDED);
            $this->expectFailure('a control query that ran then', $this->finish($control), 25, self::ENDED);
            $this->expectFailure('a query during the freeze', $this->query(self::USER, 'SELECT 1'), 1, self::REFUSED);
            $this->expectFailure('a control query during the freeze', $this->query(self::CONTROL_USER, 'SELECT 1'), 1, self::REFUSED);
        });
        $this->awaitAnswers('after the freeze');
    }

    private function vanish(): void
    {
        $running = $this->start(self::USER, 'SELECT 1 FROM pg_sleep(120)');
        $this->runtime->pause(1);
        $this->docker->run(['network', 'disconnect', $this->id, $this->id . '-postgres']);
        $this->expectFailure('a query that ran when the host vanished', $this->finish($running), 20, 'server conn crashed');
        $this->docker->run(['network', 'connect', '--alias', 'postgres', $this->id, $this->id . '-postgres']);
        $this->awaitAnswers('after the host returned');
    }

    private function awaitAnswers(string $since): void
    {
        $started = Runtime::now();
        $this->runtime->await(
            fn(): bool => array_all(
                [$this->query(self::USER, 'SELECT 1'), $this->queryAsWorker('SELECT 1'), $this->query(self::CONTROL_USER, 'SELECT 1')],
                static fn(ProcessResult $query): bool => $query->exitCode === 0,
            ),
            30,
            message: 'The pooler does not answer ' . $since . '.',
        );
        $seconds = Runtime::now() - $started;
        printf("%5.1f s  every alias answers %s\n", $seconds, $since);
        // The last attempt may have waited for a bound of its own.
        self::requireWithin('An answer ' . $since, $seconds, 6);
    }

    /** @param callable():void $during */
    private function frozen(callable $during): void
    {
        $this->docker->run(['pause', $this->id . '-postgres']);
        try {
            $during();
        } finally {
            $this->docker->run(['unpause', $this->id . '-postgres']);
        }
    }

    private function query(string $user, string $sql, string $password = self::PASSWORD, string $options = ''): ProcessResult
    {
        return $this->finish($this->start($user, $sql, $password, $options));
    }

    private function queryAsWorker(string $sql): ProcessResult
    {
        return $this->finish($this->start(self::USER, $sql, alias: Pooler::WORKER_SUFFIX));
    }

    /**
     * @param string $options libpq's start-up options, as the web server's connections carry them
     * @param string|null $alias the suffix of the alias, by default that of the user
     */
    private function start(string $user, string $sql, string $password = self::PASSWORD, string $options = '', ?string $alias = null): RunningProcess
    {
        $alias = self::DATABASE . ($alias ?? ($user === self::USER ? '' : Pooler::CONTROL_SUFFIX));

        return $this->runtime->executor->start($this->docker->command([
            'exec', '-e', 'PGPASSWORD=' . $password, '-e', 'PGOPTIONS=' . $options, $this->id . '-client',
            'psql', '-X', '-qAt', '-h', Pooler::SERVICE, '-p', (string) Pooler::PORT, '-U', $user, '-d', $alias, '-c', $sql,
        ], timeout: 60));
    }

    private function finish(RunningProcess $query): ProcessResult
    {
        return $this->runtime->wait($query, check: false);
    }

    private function expectAnswer(string $what, ProcessResult $query, float $seconds): void
    {
        self::report($what, $query);
        Runtime::require($query->exitCode === 0 && trim($query->stdout) === '1', $what . ' failed: ' . $query->stderr);
        self::requireWithin($what, $query->duration, $seconds);
    }

    private function expectFailure(string $what, ProcessResult $query, float $seconds, string $reason): void
    {
        self::report($what, $query);
        Runtime::require(
            $query->exitCode !== 0 && str_contains($query->stderr, $reason),
            sprintf('%s did not fail with "%s": %s', $what, $reason, $query->stdout . $query->stderr),
        );
        self::requireWithin($what, $query->duration, $seconds);
    }

    private static function requireWithin(string $what, float $duration, float $seconds): void
    {
        $limit = $seconds + self::CLIENT_SECONDS;
        Runtime::require($duration <= $limit, sprintf('%s took %.1f s, more than %.0f s.', $what, $duration, $limit));
    }

    private static function report(string $what, ProcessResult $query): void
    {
        $answer = $query->exitCode === 0 ? $query->stdout : $query->stderr;
        printf("%5.1f s  %s: %s\n", $query->duration, $what, strtok($answer, "\n"));
    }

    private function provision(): void
    {
        $network = $this->resources->create(ResourceKind::Network, $this->id, ['--internal']);
        $credentials = $this->id . '-credentials';
        $this->resources->create(ResourceKind::Volume, $credentials, []);
        $this->container('postgres', [
            '--network', $network,
            '--network-alias', 'postgres',
            '-e', 'POSTGRES_USER=' . self::USER,
            '-e', 'POSTGRES_PASSWORD=' . self::PASSWORD,
            '-e', 'POSTGRES_DB=' . self::DATABASE,
            $this->image,
        ]);
        $this->awaitPostgres();

        $helper = Pooler::credentialsHelper($this->image, $network, $credentials, self::USER, self::PASSWORD, self::DATABASE, 'postgres');
        $name = $this->id . '-pooler-credentials';
        $this->resources->create(ResourceKind::Container, $name, $helper['arguments'], $helper['environment']);
        $this->docker->run(['start', '--attach', $name], timeout: 60);

        $environment = [];
        foreach (Pooler::environment(self::POOLS, self::USER, self::DATABASE, 'postgres') as $variable => $value) {
            array_push($environment, '-e', $variable . '=' . $value);
        }
        $this->container('pooler', [
            '--network', $network,
            '--network-alias', Pooler::SERVICE,
            '--user', 'postgres',
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--tmpfs', Pooler::DATA_TMPFS,
            '--mount', 'type=volume,source=' . $credentials . ',target=' . Pooler::CREDENTIALS_PATH . ',readonly,volume-nocopy',
            ...$environment,
            '--entrypoint', 'baander-pooler',
            $this->image,
        ]);
        $this->container('client', [
            '--network', $network,
            '--tmpfs', Pooler::DATA_TMPFS,
            '--entrypoint', 'sleep',
            $this->image,
            'infinity',
        ]);
        $this->runtime->await(
            fn(): bool => $this->query(self::USER, 'SELECT 1')->exitCode === 0,
            30,
            .5,
            'The pooler did not become ready.',
        );
    }

    /** @param list<string> $arguments */
    private function container(string $role, array $arguments): void
    {
        $this->resources->create(ResourceKind::Container, $this->id . '-' . $role, $arguments);
        $this->docker->run(['start', $this->id . '-' . $role]);
    }

    private function awaitPostgres(): void
    {
        // The image's first start runs its scripts on a server that takes local sockets only.
        $probe = ['exec', $this->id . '-postgres', 'pg_isready', '-q', '-h', '127.0.0.1', '-U', self::USER, '-d', self::DATABASE];
        $this->runtime->await(
            fn(): bool => $this->docker->run($probe, check: false)->exitCode === 0,
            60,
            .5,
            'PostgreSQL did not become ready.',
        );
    }
}
