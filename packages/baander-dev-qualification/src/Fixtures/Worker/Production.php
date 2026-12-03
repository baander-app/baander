<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Worker;

use Baander\DevQualification\Fixtures\Runtime;

final class Production
{
    /** @param array<string,mixed> $config */
    public static function validateConfiguration(array $config, string $appHome): void
    {
        Runtime::require(($config['User'] ?? null) === 'www-data', 'Worker must run as application user');
        Runtime::require(
            ($config['Entrypoint'] ?? null) === ['/usr/local/bin/start-worker.sh'],
            'Worker target entrypoint differs',
        );
        Runtime::require(
            ($config['WorkingDir'] ?? null) === $appHome
                && in_array('APP_HOME=' . $appHome, $config['Env'] ?? [], true),
            'Worker target application layout differs',
        );
        Runtime::require(
            in_array($config['Cmd'] ?? null, [null, []], true),
            'Worker target inherited web command',
        );
        Runtime::require(
            ($config['Healthcheck']['Test'] ?? null) === ['NONE'],
            'Worker target inherited web healthcheck',
        );
        Runtime::require(
            in_array('APP_ENV=prod', $config['Env'] ?? [], true) && in_array(
                'APP_DEBUG=0',
                $config['Env'] ?? [],
                true,
            ),
            'Worker target must default to production without debug',
        );
        Runtime::require(empty($config['Volumes']), 'Worker target declares host volumes');
    }

    /** @param string $listing the colon-separated names `openssl list -tls1_3 -tls-groups` prints */
    public static function validateTlsGroups(string $listing): void
    {
        $groups = explode(':', trim($listing));
        Runtime::require(
            in_array('X25519MLKEM768', $groups, true),
            'Image OpenSSL does not list X25519MLKEM768 among its TLS 1.3 groups',
        );
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments, string $root): int
    {
        Runtime::require($arguments === [], 'Production worker qualification takes no arguments');
        // The two-command drill adds the browser checkpoint's playback proofs to this qualification,
        // so it runs under the capacity budget its operator scenario already uses.
        $twoCommand = (getenv('BAANDER_TEST_TWO_COMMAND') ?: '0') === '1';
        $runtime = new Runtime($root, budget: $twoCommand ? 'workerCapacity' : 'fixture');
        $resources = new Resources($runtime, 'worker-production');
        try {
            $docker = $resources->docker;
            $identity = $runtime->image('application')->id;
            $information = json_decode(
                $docker->run(['image', 'inspect', $identity])->stdout,
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::validateConfiguration($information[0]['Config'], $runtime->layout()->root);

            $resources->runContainer($resources->id . '-runtime', [
                '--network',
                'none',
                '--entrypoint',
                '/usr/local/bin/php',
                $identity,
                '-r',
                self::RUNTIME_PROBE,
            ]);
            $resources->runContainer($resources->id . '-platform', [
                '--network',
                'none',
                '--entrypoint',
                '/usr/bin/composer',
                $identity,
                'check-platform-reqs',
                '--no-dev',
            ]);
            $resources->runContainer($resources->id . '-file', [
                '--network',
                'none',
                '--cap-drop',
                'ALL',
                '--security-opt',
                'no-new-privileges',
                '--entrypoint',
                '/usr/local/bin/php',
                $identity,
                '-r',
                self::FILE_PROBE,
            ]);
            // Outbound TLS takes its groups from this library: no application code sets a group list.
            self::validateTlsGroups($resources->runContainer($resources->id . '-tls-groups', [
                '--network',
                'none',
                '--entrypoint',
                '/usr/bin/openssl',
                $identity,
                'list',
                '-tls1_3',
                '-tls-groups',
            ])->stdout);
            $runtime->run(
                [PHP_BINARY, 'scripts/test-worker-operator-container.php'],
                env: array_replace(
                    Checkpoint::operatorEnvironment($runtime, $resources->artifacts),
                    [
                        'BAANDER_TEST_IMAGE' => $identity,
                        'BAANDER_TEST_USE_IMAGE' => '1',
                        'BAANDER_TEST_CHECKOUT_IN_IMAGE' => '1',
                        'BAANDER_TEST_OPERATOR_IN_CONTAINER' => '1',
                    ],
                ),
                timeout: null,
                interactive: true,
                terminationGrace: 40,
            );
            return 0;
        } finally {
            $resources->close();
        }
    }

    private const string RUNTIME_PROBE = <<<'PHP_CODE'
        require 'vendor/autoload.php';
        if (is_dir('vendor/nelmio/api-doc-bundle/public') || is_dir('/home/www-data/.cache/composer')) {
            throw new RuntimeException('Production image contains documentation assets or Composer cache');
        }
        if ((glob('packages/baander-dev-*') ?: []) !== [] || (glob('packages/baander-*/tests') ?: []) !== []
            || is_dir('tests/Support/Tooling') || is_dir('tests/Tooling') || is_dir('scripts/tests')) {
            throw new RuntimeException('Production image contains development package sources or tooling tests');
        }
        foreach (['vendor/composer/installed.json', 'scripts/vendor/composer/installed.json'] as $path) {
            $installed = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            foreach ($installed['packages'] ?? $installed as $package) {
                if (str_starts_with($package['name'] ?? '', 'baander/dev-')) {
                    throw new RuntimeException('Production image installs a development-only package');
                }
            }
        }
        if (!in_array(ini_get('display_errors'), ['', '0'], true) || !in_array(ini_get('display_startup_errors'), ['', '0'], true)) {
            throw new RuntimeException('Production PHP displays runtime or startup errors');
        }
        if (ini_get('memory_limit') !== '512M') {
            throw new RuntimeException('Production PHP memory_limit must be 512M');
        }
        if (!in_array(ini_get('allow_url_fopen'), ['', '0'], true)) {
            throw new RuntimeException('Production PHP file functions open URLs');
        }
        if (!extension_loaded('gmp')) {
            throw new RuntimeException('Production PHP lacks the gmp extension');
        }
        if (!is_file('vendor/autoload_runtime.php') || Composer\InstalledVersions::isInstalled('phpunit/phpunit')
            || Composer\InstalledVersions::isInstalled('symfony/web-profiler-bundle') || is_dir('config/secrets')
            || is_file('docker/dev/juul.localdomain.key') || is_dir('.reli')) {
            throw new RuntimeException('Production image contains development artifacts or lacks runtime autoloader');
        }
        if (!is_readable('/opt/baander/java/lib/server/libjvm.so')
            || count(glob('/usr/share/java/libbluray-j2se-*.jar') ?: []) !== 1
            || count(glob('/usr/share/java/libbluray-awt-j2se-*.jar') ?: []) !== 1) {
            throw new RuntimeException('Worker image lacks the linked Java runtime or libbluray archives that BD-J menus need');
        }
        if (is_dir('/usr/lib/jvm')) {
            throw new RuntimeException('Worker image holds a Debian Java runtime beside the linked one');
        }
        PHP_CODE;
    private const string FILE_PROBE = <<<'PHP_CODE'
        Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        Swoole\Coroutine\run(static function (): void {
            $path = tempnam(sys_get_temp_dir(), 'baander-file-probe-');
            if ($path === false) { throw new RuntimeException('Cannot create production file probe'); }
            try {
                if (file_put_contents($path, 'worker file I/O') !== 15 || file_get_contents($path) !== 'worker file I/O') {
                    throw new RuntimeException('Production coroutine file I/O failed');
                }
            } finally { unlink($path); }
        });
        PHP_CODE;
}
