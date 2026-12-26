<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Worker;

use Baander\Containers\Docker\Client;
use Baander\DevQualification\Fixtures\FixtureSecrets;
use Baander\DevQualification\Fixtures\Runtime;

final class LegacyRuntime
{
    /** @param list<string> $arguments */
    public static function main(array $arguments, string $root): int
    {
        Runtime::require($arguments === [], 'Historical worker transport qualification takes no arguments');
        $runtime = new Runtime($root, budget: 'fixture');
        $resources = new Resources($runtime, 'worker');
        $docker = $resources->docker;
        $id = $resources->id;

        try {
            $resources->createNetwork($id, ['--internal']);
            $resources->startContainer($id . '-redis', [
                '--network',
                $id,
                '--network-alias',
                'redis',
                '-e',
                'REDIS_ARGS=--requirepass 6706af0164f758b3cf2c9fe7d5446dbb',
                $runtime->image('fixtureRedis')->id,
            ]);
            $resources->startContainer($id . '-postgres', [
                '--network',
                $id,
                '--network-alias',
                'postgres',
                '-e',
                'POSTGRES_USER=baander',
                '-e',
                'POSTGRES_PASSWORD=013fea06e80783d46de8a1782c1e6d0a',
                '-e',
                'POSTGRES_DB=worker_test',
                $runtime->image('postgres')->id,
            ]);
            $runtime->await(
                fn(): bool => $docker->run(
                    [
                        'exec',
                        $id . '-postgres',
                        'pg_isready',
                        '-h',
                        '127.0.0.1',
                        '-U',
                        'baander',
                        '-d',
                        'worker_test',
                    ],
                    check: false,
                )->exitCode === 0
                && $docker->run(
                    [
                        'exec',
                        '-e',
                        'REDISCLI_AUTH=6706af0164f758b3cf2c9fe7d5446dbb',
                        $id . '-redis',
                        'redis-cli',
                        'ping',
                    ],
                    check: false,
                )->stdout
                    |> trim(...) === 'PONG',
                30,
                1,
            );
            $docker->run(
                [
                    'exec',
                    '-i',
                    $id . '-postgres',
                    'psql',
                    '-X',
                    '-v',
                    'ON_ERROR_STOP=1',
                    '-U',
                    'baander',
                    '-d',
                    'worker_test',
                ],
                input: file_get_contents($root . '/tests/Fixtures/postgres-extensions.sql'),
            );
            $checkout = ($runtime->environment['BAANDER_TEST_CHECKOUT_IN_IMAGE'] ?? '0') === '1';
            $directory = $checkout ? $runtime->layout()->root : '/tmp/baander-worker-runtime';
            $resources->createContainer($id . '-app', [
                '--privileged',
                '--network',
                $id,
                '--workdir',
                $directory,
                '--entrypoint',
                'sh',
                '-e',
                'APP_ENV=prod',
                '-e',
                'APP_DEBUG=0',
                '-e',
                'XDEBUG_MODE=off',
                '-e',
                'BAANDER_LOG_LEVEL=info',
                ...FixtureSecrets::dockerFlags(),
                '-e',
                'REDIS_PASSWORD=6706af0164f758b3cf2c9fe7d5446dbb',
                '-e',
                'REDIS_URL=redis://default:6706af0164f758b3cf2c9fe7d5446dbb@redis:6379',
                '-e',
                'MESSENGER_TRANSPORT_DSN=redis://default:6706af0164f758b3cf2c9fe7d5446dbb@redis:6379/messages',
                '-e',
                'DATABASE_URL=postgresql://baander:013fea06e80783d46de8a1782c1e6d0a@postgres:5432/worker_test?serverVersion=18&charset=utf8',
                '-e',
                'DATABASE_CONTROL_URL=postgresql://baander:013fea06e80783d46de8a1782c1e6d0a@postgres:5432/worker_test?serverVersion=18&charset=utf8',
                $runtime->image('application')->id,
                '-c',
                'exec sleep infinity',
            ]);
            $docker->run(['start', $id . '-app']);
            if (!$checkout) {
                $resources->stage(
                    $id . '-app',
                    [
                        'vendor',
                        'scripts/vendor',
                        'scripts/composer.json',
                        'scripts/composer.lock',
                        'scripts/bootstrap.php',
                        'src',
                        'tests',
                        'config',
                        'packages',
                        'migrations',
                        'bin',
                        'docker/general',
                        'templates',
                        'public',
                        'phpunit.xml.dist',
                        '.env.example',
                        '.env.test',
                        'composer.json',
                        'composer.lock',
                        'translations',
                    ],
                    $directory,
                );
                $docker->run(['exec', '--user', '0', $id . '-app', 'chown', '-R', 'www-data:www-data', $directory]);
            }
            $docker->run(
                [
                    'exec',
                    '-e',
                    'BAANDER_TEST_ARTIFACTS=/tmp/' . $id . '-supervisor',
                    $id . '-app',
                    'php',
                    'tests/Fixtures/Worker/legacy-runtime.php',
                ],
                timeout: 300,
                logPath: $resources->artifacts . '/runtime.log',
                terminationGrace: 40,
            );
            echo file_get_contents($resources->artifacts . '/runtime.log');
            return 0;
        } finally {
            $runtime->cleaning = true;
            $docker = new Client($runtime->cleanupExecutor(), $docker->target, $runtime->environment);
            try {
                $collected = $docker->run(
                    ['cp', $id . '-app:/tmp/' . $id . '-supervisor', $resources->artifacts . '/supervisor'],
                    timeout: 15,
                    check: false,
                );
                if ($collected->exitCode !== 0) {
                    fwrite(STDERR, 'Supervisor log collection failed: ' . $collected->stderr . "\n");
                }
            } catch (\Throwable $error) {
                fwrite(STDERR, 'Supervisor log collection failed: ' . $error->getMessage() . "\n");
            }
            $resources->close();
        }
    }
}
