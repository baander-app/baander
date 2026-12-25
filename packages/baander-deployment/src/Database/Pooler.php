<?php

declare(strict_types=1);

namespace Baander\Deployment\Database;

use Baander\Core\EnvironmentVariable;
use Baander\Deployment\Profiles\DeploymentField;

/**
 * The transaction-mode PgBouncer every deployment reaches PostgreSQL through, run from the
 * database image. Web, ordinary workers and console commands use the application alias, named
 * like the database; worker leases, media authority checks and the scheduler use the control
 * alias and role. A preset's migrations, backups, deployment verification and development
 * checkpoints connect to PostgreSQL directly.
 */
final class Pooler
{
    public const string SERVICE = 'pooler';
    public const int PORT = 6432;
    /** PostgreSQL's own port, which the pooler's aliases and the direct connections reach. */
    public const int SERVER_PORT = 5432;
    public const string CREDENTIALS_PATH = '/etc/baander-pooler/credentials';
    public const string CONTROL_SUFFIX = '_control';
    /** The cluster's bootstrap superuser in the separate layout; it logs in over the local socket alone. */
    public const string SUPERUSER = 'postgres';
    /** PostgreSQL's local socket directory, which the database image's build compiles in. */
    public const string SOCKET_DIRECTORY = '/var/run/postgresql';

    /** Application server connections per web worker. */
    public const int APPLICATION_CONNECTIONS_PER_WEB_WORKER = 5;
    /** Control server connections the lease agents and the scheduler need without media work. */
    public const int MINIMUM_CONTROL_CONNECTIONS = 4;
    /** Direct connections for a preset's migrations, verification, checkpoints, the pooler credentials step and an operator's psql session. */
    public const int DIRECT_CONNECTIONS = 4;
    public const int SUPERUSER_SLOTS = 3;

    /**
     * Server connections derived from the deployment size, against the client concurrency
     * measured before the pooler: two web workers with four Doctrine slots each, one consumer,
     * two shared copy jobs and the control children peaked at about 19 client backends; four web
     * workers with ten slots each, four consumers and four media jobs at about 30. Transaction
     * pooling holds a server connection only for a transaction, so five application connections
     * per web worker cover every slot of the smaller size at once and half of the larger one's,
     * and further clients wait for the next free connection. The control pool covers two lease
     * agents and the scheduler, and grows by two connections for every five media slots for
     * their short authority checks.
     *
     * @param array<string,mixed> $deployment The resolved deployment profile's settings.
     * @return array{application:int,control:int,direct:int}
     */
    public static function pools(array $deployment): array
    {
        $media = DeploymentField::SharedCopySlots->path()->integer($deployment)
            + DeploymentField::VideoEncoderSlots->path()->integer($deployment)
            + DeploymentField::AudioEncoderSlots->path()->integer($deployment);

        return [
            'application' => self::APPLICATION_CONNECTIONS_PER_WEB_WORKER * DeploymentField::WebWorkers->path()->integer($deployment),
            'control' => max(self::MINIMUM_CONTROL_CONNECTIONS, intdiv(2 * $media + 4, 5)),
            'direct' => self::DIRECT_CONNECTIONS,
        ];
    }

    /**
     * The pools of the default deployment, the 16 GB transcode starting point, which development
     * instances and the source installation run when no deployment profile is set. The slot counts
     * are the application's defaults for software encoding and must follow them.
     *
     * @return array{application:int,control:int,direct:int}
     */
    public static function defaultPools(): array
    {
        return self::pools(['webWorkers' => 4, 'sharedCopySlots' => 0, 'videoEncoderSlots' => 8, 'audioEncoderSlots' => 12]);
    }

    /**
     * Why PostgreSQL or the pooler refuses the application role or the database under this name, or
     * null. The pooler's scripts take the same names; the length leaves room for CONTROL_SUFFIX.
     */
    public static function nameProblem(string $variable, string $name): ?string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,54}$/D', $name) !== 1) {
            return $variable . ' must hold 1 to 55 letters, digits and underscores and must not begin with a digit.';
        }
        $reserved = $variable === 'DB_USERNAME'
            && (in_array($name, [self::SUPERUSER, 'public', 'none'], true) || str_starts_with($name, 'pg_'));

        return $reserved ? $variable . ' must not be ' . $name . ', a role name PostgreSQL keeps for itself.' : null;
    }

    /** PostgreSQL's max_connections: both pools, the direct reserve and the superuser slots.
     * @param array{application:int,control:int,direct:int} $pools
     */
    public static function maxConnections(array $pools): int
    {
        return $pools['application'] + $pools['control'] + $pools['direct'] + self::SUPERUSER_SLOTS;
    }

    /** @return array{DATABASE_URL:string,DATABASE_CONTROL_URL:string} */
    public static function urls(string $user, #[\SensitiveParameter] string $password, string $database): array
    {
        $pooler = self::SERVICE . ':' . self::PORT;
        return [
            EnvironmentVariable::DATABASE_URL => self::url($pooler, $user, $password, $database),
            EnvironmentVariable::DATABASE_CONTROL_URL => self::url($pooler, $user . self::CONTROL_SUFFIX, $password, $database . self::CONTROL_SUFFIX),
        ];
    }

    /**
     * The role's URL for PostgreSQL itself. Its session ends with its client, while a pooled
     * client's server connection returns to the pool after each transaction and keeps the
     * backend's caches for the next client.
     */
    public static function directUrl(string $user, #[\SensitiveParameter] string $password, string $database, string $serverHost): string
    {
        return self::url($serverHost . ':' . self::SERVER_PORT, $user, $password, $database);
    }

    private static function url(string $authority, string $user, #[\SensitiveParameter] string $password, string $database): string
    {
        return 'postgresql://' . rawurlencode($user) . ':' . rawurlencode($password) . '@' . $authority . '/' . rawurlencode($database) . '?serverVersion=18&charset=utf8';
    }

    /**
     * The pooler service's environment; baander-pooler renders PgBouncer's configuration from it.
     *
     * @param array{application:int,control:int,direct:int} $pools
     * @return array<string,string>
     */
    public static function environment(array $pools, string $user, string $database, string $serverHost): array
    {
        return [
            EnvironmentVariable::BAANDER_POOLER_USER => $user,
            EnvironmentVariable::BAANDER_POOLER_DATABASE => $database,
            EnvironmentVariable::BAANDER_POOLER_SERVER_HOST => $serverHost,
            EnvironmentVariable::BAANDER_POOLER_APPLICATION_POOL_SIZE => (string) $pools['application'],
            EnvironmentVariable::BAANDER_POOLER_CONTROL_POOL_SIZE => (string) $pools['control'],
        ];
    }

    /** Covers the database image's data volume, so a pooler container leaves no anonymous volume behind. */
    public const string DATA_TMPFS = '/var/lib/postgresql:rw,noexec,nosuid,size=1m,mode=0755';

    /**
     * Compose service for the pooler. Only it mounts the credentials volume, read-only; it
     * starts once PostgreSQL is healthy and is healthy once it accepts connections.
     *
     * @param array<string,string> $environment
     * @return array<string,mixed>
     */
    public static function service(string $image, array $environment, string $credentialsVolume, string $postgresService): array
    {
        return [
            'image' => $image,
            'user' => 'postgres',
            'entrypoint' => ['baander-pooler'],
            'environment' => $environment,
            'volumes' => [['type' => 'volume', 'source' => $credentialsVolume, 'target' => self::CREDENTIALS_PATH, 'read_only' => true]],
            'tmpfs' => [self::DATA_TMPFS],
            'depends_on' => [$postgresService => ['condition' => 'service_healthy']],
            'healthcheck' => [
                'test' => ['CMD', 'pg_isready', '-h', '127.0.0.1', '-p', (string) self::PORT,
                    '-U', $environment[EnvironmentVariable::BAANDER_POOLER_USER], '-d', $environment[EnvironmentVariable::BAANDER_POOLER_DATABASE]],
                'interval' => '5s', 'timeout' => '5s', 'retries' => 24,
            ],
        ];
    }

    /**
     * Arguments for a disposable helper from the database image that applies one SCRAM
     * verifier per role over a direct connection and writes the same verifiers to the
     * credentials volume. The caller passes the listed environment names.
     *
     * Given a socket volume, the helper uses the separate superuser layout: it joins no
     * network, reaches PostgreSQL's local socket through that volume as SUPERUSER, and
     * creates the application role as a NOSUPERUSER owner of the database with the
     * extensions present. Without one, the application role is the bootstrap superuser,
     * as on a development instance, and the helper logs in as it over the network.
     *
     * @return array{arguments:list<string>,environment:array<string,string>}
     */
    public static function credentialsHelper(string $image, string $network, string $credentialsVolume, string $user, #[\SensitiveParameter] string $password, string $database, string $serverHost, ?string $socketVolume = null): array
    {
        $environment = $socketVolume === null
            ? self::credentialsEnvironment($user, $password, $database, $serverHost)
            : self::credentialsEnvironment($user, $password, $database, self::SOCKET_DIRECTORY, self::SUPERUSER);
        $arguments = ['--network', $socketVolume === null ? $network : 'none', '--tmpfs', self::DATA_TMPFS, '--cap-drop', 'ALL', '--cap-add', 'CHOWN', '--cap-add', 'FOWNER', '--cap-add', 'DAC_OVERRIDE',
            '--security-opt', 'no-new-privileges', '--user', '0:0',
            '--mount', 'type=volume,src=' . $credentialsVolume . ',dst=/credentials',
            ...($socketVolume === null ? [] : ['--mount', 'type=volume,src=' . $socketVolume . ',dst=' . self::SOCKET_DIRECTORY]),
            '--entrypoint', 'baander-pooler-credentials'];
        foreach ($environment as $key => $_) {
            array_push($arguments, '--env', $key);
        }
        return ['arguments' => [...$arguments, $image, '/credentials'], 'environment' => $environment];
    }

    /** @return array<string,string> */
    public static function credentialsEnvironment(string $user, #[\SensitiveParameter] string $password, string $database, string $serverHost, ?string $superuser = null): array
    {
        return ['PGPASSWORD' => $password, EnvironmentVariable::BAANDER_POOLER_USER => $user, EnvironmentVariable::BAANDER_POOLER_DATABASE => $database, EnvironmentVariable::BAANDER_POOLER_SERVER_HOST => $serverHost]
            + ($superuser === null ? [] : [EnvironmentVariable::BAANDER_POOLER_SUPERUSER => $superuser]);
    }
}
