<?php

declare(strict_types=1);

namespace Baander\DevQualification\Acceptance;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\TargetResolver;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Containers\Resources\ResourceKind;
use Baander\Containers\Resources\ResourceLedger;
use Closure;
use Throwable;

final class BrowserCheckpoint
{
    /** @param array<string,string> $environment */
    public function __construct(
        private readonly Client $docker,
        private readonly ToolingConfiguration $configuration,
        private readonly array $environment,
        private readonly string $repository,
    ) {}

    /**
     * The checkpoint a two-command drill starts at each browser phase: PHASE ARTIFACTS BASE_URL
     * [NETWORK [UPSTREAM]]. A recovery cleanup reads only the artifacts; another phase reuses the
     * browser container's recorded target, else resolves one. A failed command exits with its
     * code, any other failure 1.
     *
     * @param list<string> $arguments
     * @param array<string,string> $environment
     * @param Closure():void $requirements checks the host PHP before anything else runs
     */
    public static function main(array $arguments, string $repository, array $environment, Closure $requirements): int
    {
        $executor = null;
        try {
            $requirements();
            if (!chdir($repository)) {
                throw new \RuntimeException('Cannot enter repository root.');
            }
            if (count($arguments) < 3 || count($arguments) > 5) {
                throw new \RuntimeException('Usage: php scripts/test.php hook two-command-browser PHASE ARTIFACTS BASE_URL [NETWORK [UPSTREAM]]');
            }
            [$phase, $artifacts, $baseUrl] = $arguments;
            $network = self::network($arguments[3] ?? 'host');
            $upstream = self::upstream($arguments[4] ?? '');
            if ($phase === 'cleanup') {
                return self::cleanup($artifacts, $environment);
            }
            $configuration = ToolingConfiguration::forRepository($repository, $environment);
            $budget = $phase === 'movie-recovery'
                ? min(735, $configuration->budgets->seconds('workerCapacity'))
                : $configuration->budgets->seconds('browser');
            $executor = new EngineExecutor(ExecutionContext::bounded($budget, $environment, $repository));
            $target = is_file($artifacts . '/browser-container')
                ? Target::fromArray(AtomicFile::readJson($artifacts . '/browser-container')['target'])
                : new TargetResolver($executor, $environment)->resolve($configuration->docker, $artifacts . '/browser-transport');
            return new self(new Client($executor, $target, $environment), $configuration, $environment, $repository)
                ->run($phase, $artifacts, $baseUrl, $network, $upstream);
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return $error instanceof CommandFailure ? $error->getCode() : 1;
        } finally {
            $executor?->close();
        }
    }

    /** Recovery deliberately does not resolve the current image or Docker configuration.
     * @param array<string,string> $environment
     */
    public static function cleanup(string $artifacts, array $environment = []): int
    {
        $marker = $artifacts . '/browser-container';
        if (!is_file($marker)) {
            return 0;
        }
        $status = 0;
        $executor = null;
        try {
            $state = AtomicFile::readJson($marker);
            $budget = AtomicFile::readJson($artifacts . '/browser-budget.json')['cleanup'];
            $context = ExecutionContext::bounded($budget, $environment, ignoreCancellation: true);
            $executor = new EngineExecutor($context);
            $docker = new Client($executor, Target::fromArray($state['target']), $environment);
            $docker->validateIdentity();
            if (!is_dir($artifacts . '/browser')) {
                mkdir($artifacts . '/browser', 0700, true);
            }
            foreach ($state['resources'] as $resource) {
                $inspection = $docker->run(['container', 'inspect', '--', $resource['name']], check: false);
                if ($inspection->exitCode === 0) {
                    $observed = json_decode($inspection->stdout, true, flags: JSON_THROW_ON_ERROR)[0];
                    Support::check(
                        ($observed['Config']['Labels']['org.baander.tooling.run'] ?? null) === $state['token']
                        && ($resource['id'] === null || ($observed['Id'] ?? null) === $resource['id']),
                        'Browser ownership changed; preserving the receipt.',
                    );
                    $copy = $docker->run(['cp', ($resource['id'] ?? $resource['name']) . ':/work/evidence/.', $artifacts . '/browser'], check: false);
                    if ($copy->exitCode !== 0) {
                        $status = 1;
                    }
                }
            }
            $report = new ResourceLedger($marker, $docker, $environment)->cleanup($context->remaining());
            if (!$report->successful()) {
                fwrite(STDERR, $report->message() . "\n");
                $status = 1;
            }
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            $status = 1;
        } finally {
            $executor?->close();
        }
        if ($status !== 0) {
            fwrite(STDERR, "Browser evidence capture or container cleanup could not be verified.\n");
        }
        return $status;
    }

    /** Validates the Docker network the browser container joins: the host network or a named Docker network. */
    public static function network(string $network): string
    {
        if ($network === '' || $network === 'host') {
            return 'host';
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $network) !== 1) {
            throw new \InvalidArgumentException('Browser network must be "host" or a Docker network name.');
        }
        return $network;
    }

    /** Validates the "host:port" the browser's loopback forwards to; empty disables forwarding. */
    public static function upstream(string $upstream): string
    {
        if ($upstream !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*:[1-9][0-9]{0,4}$/D', $upstream) !== 1) {
            throw new \InvalidArgumentException('Browser upstream must be "host:port".');
        }
        return $upstream;
    }

    /** The browser joins the host network unless the checkpoint names a Docker network and an upstream the browser's
     *  own loopback forwards to, so a drill whose web listens only at its loopback origin is reached at that origin and
     *  a replaced web container is followed through its network alias. */
    public function run(string $phase, string $artifacts, string $baseUrl, string $network = 'host', string $upstream = ''): int
    {
        if ($phase === 'cleanup') {
            return self::cleanup($artifacts, $this->environment);
        }
        $network = self::network($network);
        $upstream = self::upstream($upstream);
        $engine = $this->environment['BAANDER_TEST_BROWSER_ENGINE'] ?? '';
        $engine = $engine === '' ? 'chromium' : $engine;
        if (!in_array($engine, ['chromium', 'firefox'], true)) {
            fwrite(STDERR, "BAANDER_TEST_BROWSER_ENGINE must be chromium or firefox.\n");
            return 64;
        }
        $marker = $artifacts . '/browser-container';
        if ($phase === 'authenticated') {
            fwrite(
                STDERR,
                "WARNING: Playback tests can produce audible tones or media through your speakers/headphones. Lower or mute system output before running; tests may change player volume.\n",
            );
            Support::check(!file_exists($marker), 'Browser checkpoint already owns a container.');
            $container = 'baander-two-command-browser-' . time() . '-' . bin2hex(random_bytes(4));
            $this->docker->assertLocalPublishedPorts();
            $selection = $this->configuration->images->role('browser');
            $package = AtomicFile::readJson($this->repository . '/ui/web/node_modules/playwright-core/package.json');
            $selection->assertPlaywrightVersion($package['version'] ?? '');
            $image = $this->docker->resolveImage($selection);
            AtomicFile::writeJson($artifacts . '/browser-budget.json', ['cleanup' => $this->configuration->budgets->seconds('cleanup')]);
            new ResourceLedger($marker, $this->docker, $this->environment)->create(ResourceKind::Container, $container, [
                '--network',
                $network,
                '--memory=2g',
                '--pids-limit=256',
                '-e',
                'BAANDER_TEST_BROWSER_ENGINE=' . $engine,
                ...($upstream === '' ? [] : ['-e', 'BAANDER_TEST_WEB_UPSTREAM=' . $upstream]),
                '--entrypoint',
                'node',
                $image->id,
                '/work/browser.mjs',
            ]);
            $workspace = Support::temporary('baander-browser-checkpoint.');
            try {
                mkdir($workspace . '/node_modules', 0700);
                $this->docker->executor->run(new ProcessSpec([
                    'cp',
                    '-R',
                    $this->repository . '/ui/web/node_modules/playwright-core',
                    $workspace . '/node_modules/playwright-core',
                ], environment: $this->environment, processGroup: true, replaceEnvironment: true));
                Support::check(
                    copy($this->repository . '/ui/web/tests/e2e/two-command/browser.mjs', $workspace . '/browser.mjs'),
                    'Cannot copy browser probe.',
                );
                if (($this->environment['BAANDER_TEST_MOVIE_RECOVERY'] ?? '0') === '1') {
                    Support::check(
                        copy($this->repository . '/ui/web/tests/e2e/playback-destinations/movie-recovery-observer.ts', $workspace . '/movie-recovery-observer.ts'),
                        'Cannot copy movie recovery observer.',
                    );
                }
                $this->docker->run(['cp', $workspace, $container . ':/work']);
            } finally {
                Support::removeTree($workspace);
            }
            $this->docker->run(['start', $container]);
            for ($attempt = 0; $attempt < 100; $attempt++) {
                if ($this->docker->run(
                    ['exec', $container, 'test', '-s', '/work/browser-port'],
                    check: false,
                )->exitCode === 0) {
                    break;
                }
                usleep(100000);
            }
        }
        $receipt = AtomicFile::readJson($marker);
        $container = $receipt['resources'][0]['id'] ?? $receipt['resources'][0]['name'];
        $credentials = json_decode(
            (string) file_get_contents($artifacts . '/browser.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $body = json_encode(
            ['phase' => $phase, 'credentials' => $credentials, 'baseUrl' => $baseUrl],
            JSON_THROW_ON_ERROR,
        );
        $javascript = <<<'JS'
import { readFile } from "node:fs/promises";
let body = ""; for await (const chunk of process.stdin) body += chunk;
const phase = JSON.parse(body).phase;
const phaseTimeout = {"client-controls": 360000, "movie-recovery": 720000, "attached": 120000, "worker-recovered": 180000}[phase] ?? 90000;
const port = await readFile("/work/browser-port", "utf8");
const response = await fetch(`http://127.0.0.1:${port}`, {method:"POST", body, signal:AbortSignal.timeout(phaseTimeout)});
console.log(await response.text());
if (!response.ok) process.exitCode = 1;
JS;
        $result = $this->docker->run(
            ['exec', '-i', $container, 'node', '--input-type=module', '-e', $javascript],
            input: $body,
            timeout: $phase === 'movie-recovery'
                ? min(735, $this->configuration->budgets->seconds('workerCapacity'))
                : $this->configuration->budgets->seconds('browser'),
            check: false,
        );
        fwrite(STDOUT, $result->stdout);
        fwrite(STDERR, $result->stderr);
        return $result->exitCode;
    }
}
