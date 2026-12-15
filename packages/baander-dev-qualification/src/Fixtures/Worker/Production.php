<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Worker;

use Baander\DevQualification\Fixtures\Failure;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\Filesystem\AtomicFile;

final class Production
{
    /** curl's CURLE_SSL_CONNECT_ERROR: the TLS handshake failed. */
    private const int CURL_SSL_CONNECT_ERROR = 35;
    /** Names the file that records the image ID whose production probes last passed. */
    private const string PROBE_RECEIPT = 'BAANDER_TEST_PRODUCTION_PROBE_RECEIPT';
    /** The exit status for a browser engine the two-command drill cannot drive. */
    public const int UNSUPPORTED_ENGINE = 64;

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

    /**
     * PHP's curl extension, with its default groups, completes a request to a server that accepts
     * only X25519MLKEM768. The same request restricted to X25519 has to fail its handshake, or the
     * server accepted a classical group and the first request proved nothing.
     *
     * @param string $report the JSON the outbound key-exchange probe prints: curl's error number,
     *                       error message and HTTP status for the default and the restricted request
     */
    public static function validateOutboundKeyExchange(string $report): void
    {
        $requests = json_decode($report, true);
        $default = is_array($requests) && is_array($requests['default'] ?? null) ? $requests['default'] : [];
        $restricted = is_array($requests) && is_array($requests['x25519'] ?? null) ? $requests['x25519'] : [];
        $error = is_string($default['error'] ?? null) && $default['error'] !== '' ? ': ' . $default['error'] : '';
        Runtime::require(
            ($default['errno'] ?? null) === 0 && ($default['status'] ?? null) === 200,
            'PHP curl with its default groups did not complete a request to a server that accepts only X25519MLKEM768' . $error,
        );
        Runtime::require(
            ($restricted['errno'] ?? null) === self::CURL_SSL_CONNECT_ERROR,
            'The X25519MLKEM768-only server did not refuse the handshake of a request restricted to X25519',
        );
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments, string $root): int
    {
        Runtime::require($arguments === [], 'Production worker qualification takes no arguments');
        // The two-command drill adds the browser checkpoint's playback proofs to this qualification,
        // so it runs under the capacity budget its operator scenario already uses.
        $twoCommand = (getenv('BAANDER_TEST_TWO_COMMAND') ?: '0') === '1';
        if ($twoCommand) {
            self::admitTwoCommand(getenv());
        }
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

            if (!self::probeOnce($runtime->environment, $identity, static fn() => self::probe($resources, $identity))) {
                fwrite(STDERR, 'Production image probes skipped: their receipt names image ' . $identity . ".\n");
            }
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

    /**
     * The two-command drill qualifies the worker image this checkout built and drives one browser
     * engine; both are checked before any container starts.
     *
     * @param array<string,string> $environment
     */
    public static function admitTwoCommand(array $environment): void
    {
        Runtime::require(
            ($environment['BAANDER_TEST_IMAGE'] ?? '') !== '',
            'BAANDER_TEST_IMAGE: Set the production worker target built from this checkout.',
        );
        $engine = ($environment['BAANDER_TEST_BROWSER_ENGINE'] ?? '') ?: 'chromium';
        if (!in_array($engine, ['chromium', 'firefox'], true)) {
            throw new Failure('BAANDER_TEST_BROWSER_ENGINE must be chromium or firefox.', self::UNSUPPORTED_ENGINE);
        }
    }

    /**
     * Runs the image probes unless the receipt file the environment names holds this image ID and a
     * newline; only a pass of every probe rewrites the receipt, by rename. The probes depend on the
     * image and the Docker daemon alone, so a receipt belongs to one job's workspace, whose drills
     * share a daemon. Without the variable every call probes.
     *
     * @param array<string,string> $environment
     * @param callable():void $probes
     * @return bool whether the probes ran
     */
    public static function probeOnce(array $environment, string $identity, callable $probes): bool
    {
        $receipt = $environment[self::PROBE_RECEIPT] ?? '';
        if ($receipt !== '' && is_file($receipt) && file_get_contents($receipt) === $identity . "\n") {
            return false;
        }
        $probes();
        if ($receipt !== '') {
            AtomicFile::write($receipt, $identity . "\n");
        }
        return true;
    }

    private static function probe(Resources $resources, string $identity): void
    {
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
        // The build's disc library gate runs in the runtime stage; the
        // worker target adds layers after it, and only a gate run in the
        // final image catches one that reinstalls Debian's package.
        $resources->runContainer($resources->id . '-disc-library', [
            '--network',
            'none',
            '--entrypoint',
            '/usr/local/bin/disc-library-gate',
            $identity,
            'image',
        ]);
        // Outbound HTTPS goes through PHP's curl extension, which takes its groups from the
        // image's OpenSSL and its configuration: no application code sets a group list.
        self::validateOutboundKeyExchange($resources->runContainer($resources->id . '-outbound-tls', [
            '--network',
            'none',
            '--entrypoint',
            '/bin/sh',
            $identity,
            '-c',
            self::OUTBOUND_TLS_SERVER,
            'outbound-tls',
            self::OUTBOUND_TLS_PROBE,
        ])->stdout);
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
            || is_file('docker/dev/juul.localdomain.key')) {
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
    /**
     * Starts the image's `openssl s_server` on loopback with a throwaway certificate, accepting TLS
     * 1.3 with X25519MLKEM768 alone, then runs the probe it is given on the server's directory.
     */
    private const string OUTBOUND_TLS_SERVER = <<<'SHELL'
        set -eu
        directory=$(mktemp -d)
        /usr/bin/openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 1 \
            -keyout "$directory/server.key" -out "$directory/server.crt" \
            -subj /CN=outbound-tls.baander.app -addext subjectAltName=IP:127.0.0.1 >/dev/null
        /usr/bin/openssl s_server -accept 127.0.0.1:8443 -key "$directory/server.key" -cert "$directory/server.crt" \
            -tls1_3 -groups X25519MLKEM768 -www </dev/null >"$directory/server.log" 2>&1 &
        exec /usr/local/bin/php -r "$1" "$directory"
        SHELL;
    /**
     * Requests the server the shell started twice through PHP's curl extension: with its default
     * groups, and restricted to X25519. Prints each request's outcome as JSON.
     */
    private const string OUTBOUND_TLS_PROBE = <<<'PHP_CODE'
        $directory = $argv[1];
        $deadline = microtime(true) + 10;
        while (($socket = @stream_socket_client('tcp://127.0.0.1:8443', timeout: 0.2)) === false) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The X25519MLKEM768-only server did not start: ' . file_get_contents($directory . '/server.log'));
            }
            usleep(50000);
        }
        fclose($socket);
        $request = static function (array $options) use ($directory): array {
            $curl = curl_init('https://127.0.0.1:8443/');
            curl_setopt_array($curl, [CURLOPT_CAINFO => $directory . '/server.crt', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '*'] + $options);
            curl_exec($curl);
            return ['errno' => curl_errno($curl), 'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'error' => curl_error($curl)];
        };
        echo json_encode(['default' => $request([]), 'x25519' => $request([CURLOPT_SSL_EC_CURVES => 'X25519'])], JSON_THROW_ON_ERROR);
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
