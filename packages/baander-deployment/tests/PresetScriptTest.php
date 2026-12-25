<?php

declare(strict_types=1);

namespace Baander\Deployment\Tests;

use Baander\Configuration\Sources\JsonDocument;
use Baander\Containers\Docker\Target;
use Baander\Deployment\Presets\Configuration;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Runs deploy/preset/deploy.sh against a stand-in for the Docker client that records its calls. */
final class PresetScriptTest extends TestCase
{
    private const string OPERATOR = 'registry.baander.app/operator:1.4';

    private string $directory;

    /** @var resource */
    private $socket;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-deploy-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/bin', 0700, true);
        $socket = stream_socket_server('unix://' . $this->directory . '/docker.sock');
        self::assertNotFalse($socket);
        $this->socket = $socket;
        $this->writeExecutable('docker', <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\0' "DOCKER_HOST=${DOCKER_HOST:-}" "$@" >> "$DOCKER_LOG"
printf '\n\0' >> "$DOCKER_LOG"
case "$1 ${2:-}" in
    'context inspect') [[ "$3 $4" == '--format {{.Endpoints.docker.Host}}' ]] && printf '%s\n' "$DOCKER_ENDPOINT" ;;
    'image inspect') [[ "$3" != "${MISSING_IMAGE:-}" ]] ;;
    'build '*) [[ -z ${BUILDX_BUILDER:-} ]] ;;
    'run '*)
        printf '%s' "$PPID" > "$DOCKER_LOG.parent"
        printf 'tool report\n'
        printf 'tool notice\n' >&2
        [[ -z ${FAILING_CALL:-} || " $* " != *"$FAILING_CALL"* ]] || exit 23
        ;;
esac
SH);
    }

    protected function tearDown(): void
    {
        fclose($this->socket);
        new Filesystem()->remove($this->directory);
    }

    public function testAnActionRunsTheConfiguredOperatorImageAsTheCallerWithItsFilesAtTheirOwnPaths(): void
    {
        $config = $this->configuration('a preset.json');
        $state = $this->directory . '/state';

        $result = $this->deploy(['start', '--config', $config, '--state', $state, '--workers-removed']);

        self::assertSame([0, "tool report\n", "tool notice\n"], $result);
        $call = $this->onlyRun();
        self::assertSame(
            ['deploy-preset', 'start', '--config', $config, '--state', $state, '--workers-removed'],
            array_slice($call, -7),
        );
        self::assertSame([self::OPERATOR, '-ec'], array_slice($call, -10, 2));
        self::assertStringEndsWith("\nexec php \"\$APP_HOME/scripts/deploy-preset.php\" \"\$@\"", $call[count($call) - 8]);
        // An init process passes signals on, and SELinux would keep the container from the caller's files.
        self::assertContains('--init', $call);
        self::assertSame(['no-new-privileges', 'label=disable'], self::option($call, '--security-opt'));
        $owner = stat($this->directory . '/docker.sock');
        self::assertNotFalse($owner);
        self::assertSame($owner['uid'] . ':' . $owner['gid'], self::option($call, '--user')[0]);
        self::assertSame([(string) $owner['gid']], self::option($call, '--group-add'));
        self::assertSame(['none'], self::option($call, '--network'));
        self::assertSame(['HOME=/tmp', 'DOCKER_HOST=unix://' . $this->directory . '/docker.sock'], self::option($call, '--env'));
        self::assertSame([
            self::mount($this->directory . '/docker.sock'),
            self::mount($config) . ',readonly',
            self::mount($state),
            ...(is_dir('/dev/dri') ? [self::mount('/dev/dri') . ',readonly'] : []),
        ], self::option($call, '--mount'));
        self::assertSame(0700, fileperms($state) & 0777);
        // The client takes the script's place, so that a signal to the script reaches the tool.
        self::assertSame((string) getmypid(), file_get_contents($this->directory . '/docker.log.parent'));
    }

    public function testTheToolsExitStatusIsTheScripts(): void
    {
        [$status, $output, $errors] = $this->deploy(
            ['start', '--config', $this->configuration(), '--state', $this->directory . '/state'],
            ['FAILING_CALL' => 'deploy-preset.php'],
        );

        self::assertSame([23, "tool report\n", "tool notice\n"], [$status, $output, $errors]);
    }

    public function testARelativeConfigurationPathReachesTheToolAsAnAbsoluteOne(): void
    {
        $config = $this->configuration();

        $this->deploy(['render', '--config', basename($config), '--state', $this->directory . '/state']);

        self::assertSame([$config], self::option($this->onlyRun(), '--config'));
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     */
    #[DataProvider('imageSelections')]
    public function testTheOperatorImageComesFromTheFilesTheActionWorksOn(string $expected, array $arguments, array $environment = []): void
    {
        $this->configuration();
        $this->savedDeployment();

        [$status, , $errors] = $this->deploy(
            array_map(fn(string $argument): string => str_replace('{directory}', $this->directory, $argument), $arguments),
            $environment,
        );

        self::assertSame(0, $status, $errors);
        $call = $this->onlyRun();
        self::assertSame($expected, $call[array_search('-ec', $call, true) - 1]);
    }

    /** @return iterable<string,array{0:string,1:list<string>,2?:array<string,string>}> */
    public static function imageSelections(): iterable
    {
        $config = ['--config', '{directory}/preset.json', '--state', '{directory}/saved'];
        $saved = ['--state', '{directory}/saved'];
        yield 'the given configuration, before the saved one' => [self::OPERATOR, ['start', ...$config]];
        yield 'the saved deployment to stop' => ['baander-operator:saved', ['stop', ...$saved]];
        yield 'the saved deployment to report' => ['baander-operator:saved', ['status', ...$saved]];
        yield 'the build\'s own name without either' => ['baander-operator:local', ['generate', '--size', '4', '--capability', 'remux']];
        yield 'the caller\'s choice before all' => ['baander-operator:chosen', ['start', ...$config], ['BAANDER_OPERATOR_IMAGE' => 'baander-operator:chosen']];
    }

    public function testASavedDeploymentStaysOnTheDaemonItWasRenderedAgainst(): void
    {
        $other = stream_socket_server('unix://' . $this->directory . '/other.sock');
        self::assertNotFalse($other);
        $this->savedDeployment(endpoint: 'unix://' . $this->directory . '/other.sock');

        [$status, , $errors] = $this->deploy(['status', '--state', $this->directory . '/saved']);
        fclose($other);

        self::assertSame(0, $status, $errors);
        self::assertSame(['HOME=/tmp', 'DOCKER_HOST=unix://' . $this->directory . '/other.sock'], self::option($this->onlyRun(), '--env'));
        self::assertContains(self::mount($this->directory . '/other.sock'), self::option($this->onlyRun(), '--mount'));
        self::assertSame(['DOCKER_HOST=unix://' . $this->directory . '/other.sock'], $this->daemons());
    }

    /** The saved record names the client that manages the deployment, and the operator image holds no other. */
    public function testADeploymentOfTheToolOnTheHostIsLeftToThatTool(): void
    {
        $this->savedDeployment(client: '/usr/bin/docker');

        [$status, , $errors] = $this->deploy(['stop', '--state', $this->directory . '/saved']);

        self::assertSame(1, $status);
        self::assertStringContainsString('manage it with that tool', $errors);
        self::assertSame([], $this->calls('run'));
    }

    public function testAStateDirectoryTheCallerMayNotReadIsNotReportedAsMissing(): void
    {
        $this->savedDeployment();
        chmod($this->directory . '/saved', 0);
        if (is_executable($this->directory . '/saved')) {
            self::markTestSkipped('The superuser may read every directory.');
        }

        [$status, , $errors] = $this->deploy(['status', '--state', $this->directory . '/saved']);
        chmod($this->directory . '/saved', 0700);

        self::assertSame(1, $status);
        self::assertStringContainsString('run this command as its owner', $errors);
    }

    /** @param array<string,mixed> $expected */
    #[DataProvider('clientSettings')]
    public function testTheToolsDockerClientHasTheCallersLoginsAndProxies(array $expected, string $settings): void
    {
        mkdir($this->directory . '/.docker');
        file_put_contents($this->directory . '/.docker/config.json', $settings);
        $this->savedDeployment();
        $this->deploy(['status', '--state', $this->directory . '/saved']);
        $call = $this->onlyRun();
        self::assertContains('type=bind,src=' . $this->directory . '/.docker/config.json,dst=/run/docker-client.json,readonly', self::option($call, '--mount'));

        // The container's part, with the mounted file at its host path and a tool that prints the result.
        mkdir($this->directory . '/image/scripts', recursive: true);
        file_put_contents($this->directory . '/image/scripts/deploy-preset.php', '<?php echo implode(" ", array_slice($argv, 1)), "\n", file_get_contents(getenv("HOME") . "/.docker/config.json");');
        mkdir($this->directory . '/container');
        $script = str_replace('/run/docker-client.json', $this->directory . '/.docker/config.json', $call[array_search('-ec', $call, true) + 1]);
        [$status, $output, $errors] = $this->execute(['sh', '-ec', $script, 'deploy-preset', 'status'], ['HOME' => $this->directory . '/container', 'APP_HOME' => $this->directory . '/image']);

        self::assertSame(0, $status, $errors);
        [$arguments, $written] = explode("\n", $output, 2);
        self::assertSame('status', $arguments);
        self::assertSame($expected, json_decode($written, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0600, fileperms($this->directory . '/container/.docker/config.json') & 0777);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function clientSettings(): iterable
    {
        yield 'a stored login and a proxy' => [
            ['auths' => ['registry.baander.app' => ['auth' => 'bG9naW4=']], 'proxies' => ['default' => ['httpProxy' => 'http://proxy.baander.app:3128']]],
            '{"auths": {"registry.baander.app": {"auth": "bG9naW4="}}, "proxies": {"default": {"httpProxy": "http://proxy.baander.app:3128"}}, "currentContext": "desktop"}',
        ];
        yield 'logins in a credential helper' => [[], '{"auths": {"registry.baander.app": {}}, "credsStore": "desktop", "credHelpers": {"mirror.baander.app": "pass"}}'];
        yield 'an empty file' => [[], ''];
    }

    public function testAnOperatorImageTheDaemonLacksStopsTheActionBeforeAnyChange(): void
    {
        $state = $this->directory . '/state';

        [$status, $output, $errors] = $this->deploy(
            ['start', '--config', $this->configuration(), '--state', $state],
            ['MISSING_IMAGE' => self::OPERATOR],
        );

        self::assertSame([1, ''], [$status, $output]);
        self::assertStringContainsString('does not have the operator image ' . self::OPERATOR, $errors);
        self::assertSame([], $this->calls('run'));
        self::assertSame([], $this->calls('pull'));
        self::assertDirectoryDoesNotExist($state);
    }

    public function testPullFetchesTheOperatorImageBeforeItRunsInIt(): void
    {
        $this->deploy(['pull', '--config', $this->configuration(), '--state', $this->directory . '/state'], ['MISSING_IMAGE' => self::OPERATOR]);

        self::assertSame([['pull', '--quiet', self::OPERATOR]], $this->calls('pull'));
        $steps = array_column($this->calls(), 0) |> (static fn(array $names): array => array_intersect($names, ['pull', 'run']));
        self::assertSame(['pull', 'run'], array_values($steps));
    }

    /** @param list<string> $arguments */
    #[DataProvider('refusals')]
    public function testRefusesWhatItCannotRunBeforeStartingAContainer(string $message, array $arguments, string $endpoint = ''): void
    {
        $this->configuration();
        file_put_contents($this->directory . '/no-operator.json', '{"images": {"application": "baander-app:local"}}');

        [$status, $output, $errors] = $this->deploy(
            array_map(fn(string $argument): string => str_replace('{directory}', $this->directory, $argument), $arguments),
            $endpoint === '' ? [] : ['DOCKER_ENDPOINT' => $endpoint],
        );

        self::assertSame([1, ''], [$status, $output]);
        self::assertStringContainsString($message, $errors);
        self::assertSame([], $this->calls('run'));
        self::assertSame([], glob($this->directory . '/state*'));
    }

    /** @param list<string> $arguments */
    #[TestWith([[]])]
    #[TestWith([['--help']])]
    #[TestWith([['build', '--help']])]
    #[TestWith([['start', '-h']])]
    public function testHelpNeedsNoDaemon(array $arguments): void
    {
        [$status, $output] = $this->deploy($arguments);

        self::assertSame(0, $status);
        self::assertStringContainsString('deploy.sh start    --config FILE', $output);
        self::assertSame([], $this->calls());
    }

    /** @return iterable<string,array{0:string,1:list<string>,2?:string}> */
    public static function refusals(): iterable
    {
        $state = ['--state', '{directory}/state'];
        yield 'a daemon on the network' => ['not on tcp://docker.baander.app:2376', ['generate'], 'tcp://docker.baander.app:2376'];
        yield 'a socket that is not there' => ['socket does not exist', ['generate'], 'unix:///nonexistent/docker.sock'];
        yield 'a missing configuration' => ['configuration does not exist', ['start', '--config', '{directory}/other.json', ...$state]];
        yield 'a configuration without an operator image' => ['names no operator image', ['start', '--config', '{directory}/no-operator.json', ...$state]];
        yield 'a relative state directory' => ['needs an absolute path, not state', ['status', '--state', 'state']];
        yield 'a relative output' => ['needs an absolute path, not preset.json', ['generate', '--output', 'preset.json']];
        yield 'an option joined to its value' => ['Write --state and its value as two words', ['status', '--state={directory}/state']];
        yield 'an unknown action' => ['Unknown action: restart', ['restart', ...$state]];
        yield 'a path that Docker reads as two options' => ['path with a comma', ['start', '--config', '{directory}/preset.json', '--state', '{directory}/state,readonly']];
        yield 'an option without its value' => ['--state requires a value', ['status', '--state']];
        yield 'a directory without a deployment' => ['no saved deployment', ['stop', ...$state]];
    }

    public function testGenerateWritesItsOutputThroughTheCallersDirectory(): void
    {
        $output = $this->directory . '/private/preset.json';

        [$status, , $errors] = $this->deploy(['generate', '--size', '4', '--capability', 'remux', '--output', $output]);

        self::assertSame(0, $status, $errors);
        self::assertContains(self::mount($this->directory . '/private'), self::option($this->onlyRun(), '--mount'));
        self::assertSame(0700, fileperms($this->directory . '/private') & 0777);
    }

    public function testBuildProducesEveryImageOfOneRevisionAndPrintsTheirConfiguration(): void
    {
        $checkout = $this->checkout();

        [$status, $output, $errors] = $this->deploy(
            ['build', '--tag', 'v2', '--revision', 'abc123'],
            ['BUILDX_BUILDER' => 'another-daemon'],
            $checkout . '/deploy/preset/deploy.sh',
        );

        self::assertSame(0, $status, $errors);
        [$frontend, $packages, $application, $worker, $operator] = $this->calls('run');
        self::assertSame(['/src/ui/web'], self::option($frontend, '--workdir'));
        self::assertContains('type=bind,src=' . $checkout . ',dst=/src', self::option($frontend, '--mount'));
        self::assertSame(1, preg_match('/^FROM (node:\S+@sha256:[0-9a-f]{64}) AS node-dist$/m', (string) file_get_contents($checkout . '/Dockerfile'), $node));
        self::assertContains($node[1], $frontend);
        self::assertStringContainsString('yarn build', (string) end($frontend));
        self::assertStringContainsString('composer --working-dir=scripts install', (string) end($packages));
        $built = static fn(string $name): string => 'baander-' . $name . ':v2';
        $unfinished = static fn(string $name): string => $built($name) . '-unfinished';
        foreach (['app' => ['production', $application], 'worker' => ['worker', $worker], 'operator' => ['dev-operator', $operator]] as $name => [$target, $call]) {
            self::assertContains('ghcr.io/baander-app/baander-operator:latest', $call);
            self::assertSame([[$target], ['abc123'], [$unfinished($name)], [$checkout . '/var/image-builds/' . $name . '.log']], [
                self::option($call, '--target'),
                self::option($call, '--revision'),
                self::option($call, '--tag'),
                self::option($call, '--log'),
            ]);
            self::assertContains(self::mount($checkout), self::option($call, '--mount'));
            self::assertSame([$checkout], self::option($call, '--workdir'));
            self::assertStringEndsWith("\nexec php scripts/build-application.php \"\$@\"", $call[array_search('-ec', $call, true) + 1]);
        }
        // Packages and base images come from the network.
        self::assertSame([], array_merge(...array_map(static fn(array $call): array => self::option($call, '--network'), $this->calls('run'))));
        self::assertSame(
            [['build', '--file', $checkout . '/docker/postgres/Dockerfile', '--tag', $unfinished('database'), $checkout . '/docker']],
            $this->calls('build'),
        );
        $names = ['app', 'worker', 'operator', 'database'];
        self::assertSame(array_map(static fn(string $name): array => ['tag', $unfinished($name), $built($name)], $names), $this->calls('tag'));
        self::assertSame(array_map(static fn(string $name): array => ['image', 'rm', $unfinished($name)], $names), array_slice($this->calls(), -4));

        $example = JsonDocument::read(dirname(__DIR__, 3) . '/deploy/preset/example-4gb-remux.json');
        $printed = json_decode('{' . $output . '}', true, flags: JSON_THROW_ON_ERROR);
        $configuration = Configuration::fromArray(array_replace($example, $printed));
        self::assertSame([
            'application' => $built('app'),
            'worker' => $built('worker'),
            'operator' => $built('operator'),
            'postgres' => $built('database'),
            'gateway' => $example['images']['gateway'],
            'redis' => $example['images']['redis'],
        ], $printed['images']);
        self::assertSame($built('operator'), $configuration->toArray()['images']['operator']);
    }

    public function testBuildTakesTheRevisionFromGitAndItsPhpFromTheNamedImage(): void
    {
        $checkout = $this->checkout();
        $git = fn(string ...$arguments): array => $this->execute(['git', '-C', $checkout, '-c', 'user.name=Test', '-c', 'user.email=test@baander.app', '-c', 'commit.gpgsign=false', ...$arguments], []);
        $git('init', '--quiet');
        $git('add', '--all');
        $git('commit', '--quiet', '--message', 'Release');
        $git('tag', 'v1.0');
        $revision = rtrim($git('rev-parse', 'HEAD')[1]);
        self::assertSame(1, preg_match('/^[0-9a-f]{40}$/D', $revision));

        [$status, , $errors] = $this->deploy(
            ['build'],
            ['BAANDER_BUILD_IMAGE' => 'baander-operator:installed', 'BAANDER_FFMPEG_IMAGE' => 'registry.baander.app/ffmpeg:own'],
            $checkout . '/deploy/preset/deploy.sh',
        );
        file_put_contents($checkout . '/Dockerfile', "\n# Changed\n", FILE_APPEND);
        $this->deploy(['build'], script: $checkout . '/deploy/preset/deploy.sh');

        self::assertSame(0, $status, $errors);
        $runs = $this->calls('run');
        self::assertCount(10, $runs);
        foreach (array_slice($runs, 1, 4) as $call) {
            self::assertContains('baander-operator:installed', $call);
            self::assertContains('BAANDER_FFMPEG_IMAGE', self::option($call, '--env'));
        }
        self::assertSame([$revision], self::option($runs[2], '--revision'));
        self::assertSame(['tag', 'baander-app:local-unfinished', 'baander-app:local'], $this->calls('tag')[0]);
        self::assertSame([$revision . '-dirty'], self::option($runs[7], '--revision'));
    }

    public function testASourceExportInsideAnotherRepositoryNeedsANamedRevision(): void
    {
        $checkout = $this->checkout();
        $this->execute(['git', '-C', $this->directory, 'init', '--quiet'], []);

        [$status, , $errors] = $this->deploy(['build'], script: $checkout . '/deploy/preset/deploy.sh');

        self::assertSame(1, $status);
        self::assertStringContainsString('name its revision with --revision', $errors);
    }

    /** The build tool refuses a log directory that others can write to, which a umask of 0002 creates. */
    public function testTheLogDirectoryIsTheCallersAloneToWrite(): void
    {
        $checkout = $this->checkout();
        $umask = umask(0002);
        try {
            [$status, , $errors] = $this->deploy(['build', '--revision', 'abc123'], script: $checkout . '/deploy/preset/deploy.sh');
        } finally {
            umask($umask);
        }

        self::assertSame(0, $status, $errors);
        self::assertSame(0755, fileperms($checkout . '/var/image-builds') & 0777);
    }

    public function testAFailedImageBuildLeavesTheTagsOfTheRunningRelease(): void
    {
        $checkout = $this->checkout();

        [$status, $output, $errors] = $this->deploy(
            ['build', '--revision', 'abc123'],
            ['FAILING_CALL' => '--target dev-operator'],
            $checkout . '/deploy/preset/deploy.sh',
        );

        self::assertSame([23, ''], [$status, $output]);
        self::assertStringContainsString('its log is ' . $checkout . '/var/image-builds/operator.log', $errors);
        self::assertSame([], $this->calls('tag'));
    }

    public function testAFailedStepEndsTheBuild(): void
    {
        [$status, $output] = $this->deploy(
            ['build', '--revision', 'abc123'],
            ['FAILING_CALL' => 'yarn build'],
            $this->checkout() . '/deploy/preset/deploy.sh',
        );

        self::assertSame([23, ''], [$status, $output]);
        self::assertCount(1, $this->calls('run'));
        self::assertSame([], $this->calls('build'));
    }

    public function testBuildNeedsASourceCheckout(): void
    {
        mkdir($this->directory . '/download/preset', 0700, true);
        copy(dirname(__DIR__, 3) . '/deploy/preset/deploy.sh', $this->directory . '/download/preset/deploy.sh');

        [$status, , $errors] = $this->deploy(['build', '--revision', 'abc123'], script: $this->directory . '/download/preset/deploy.sh');

        self::assertSame(1, $status);
        self::assertStringContainsString('build needs a source checkout', $errors);
        self::assertSame([], $this->calls('run'));
    }

    /** A checkout with the files the build command reads. */
    private function checkout(): string
    {
        $root = dirname(__DIR__, 3);
        $checkout = $this->directory . '/checkout';
        foreach (['Dockerfile', 'deploy/preset/deploy.sh', 'deploy/preset/example-16gb-transcode.json', 'scripts/build-application.php'] as $file) {
            new Filesystem()->copy($root . '/' . $file, $checkout . '/' . $file);
        }

        return $checkout;
    }

    /** A state directory as the state store writes it: the resolved images are objects, the configured ones references. */
    private function savedDeployment(string $client = '/usr/local/bin/docker', ?string $endpoint = null): void
    {
        mkdir($this->directory . '/saved', 0700);
        file_put_contents($this->directory . '/saved/state.json', json_encode([
            'configuration' => ['images' => ['application' => 'baander-app:saved', 'operator' => 'baander-operator:saved']],
            'target' => new Target($client, $endpoint ?? 'unix://' . $this->directory . '/docker.sock', 'daemon', null, null)->toArray(),
            'images' => ['operator' => ['id' => 'sha256:' . str_repeat('a', 64), 'reference' => 'baander-operator:saved']],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function configuration(string $name = 'preset.json'): string
    {
        $example = JsonDocument::read(dirname(__DIR__, 3) . '/deploy/preset/example-4gb-remux.json');
        $example['images']['operator'] = self::OPERATOR;
        $path = $this->directory . '/' . $name;
        file_put_contents($path, json_encode($example, JSON_THROW_ON_ERROR));

        return $path;
    }

    private function writeExecutable(string $name, string $contents): void
    {
        $path = $this->directory . '/bin/' . $name;
        file_put_contents($path, $contents);
        chmod($path, 0755);
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     * @return array{int,string,string} exit status, standard output and standard error
     */
    private function deploy(array $arguments, array $environment = [], ?string $script = null): array
    {
        return $this->execute(['bash', $script ?? dirname(__DIR__, 3) . '/deploy/preset/deploy.sh', ...$arguments], [
            'HOME' => $this->directory,
            'PATH' => $this->directory . '/bin:' . getenv('PATH'),
            'DOCKER_LOG' => $this->directory . '/docker.log',
            'DOCKER_ENDPOINT' => 'unix://' . $this->directory . '/docker.sock',
            ...$environment,
        ]);
    }

    /**
     * @param list<string> $command
     * @param array<string,string> $environment
     * @return array{int,string,string} exit status, standard output and standard error
     */
    private function execute(array $command, array $environment): array
    {
        $inherited = array_filter(getenv(), static fn(string $key): bool => preg_match('/^(BAANDER|DOCKER|BUILDX|BUILDKIT|GIT)_/', $key) !== 1, ARRAY_FILTER_USE_KEY);
        $executor = new EngineExecutor(ExecutionContext::bounded(60, []));
        try {
            $result = $executor->run(
                new ProcessSpec($command, $this->directory, array_replace($inherited, $environment), replaceEnvironment: true),
                new CompletionPolicy(null),
            );
        } finally {
            $executor->close();
        }

        return [$result->exitCode, $result->stdout, $result->stderr];
    }

    /** @return list<list<string>> the recorded Docker calls, or only those of one subcommand */
    private function calls(?string $subcommand = null): array
    {
        $calls = array_map(static fn(array $call): array => array_slice($call, 1), $this->recorded());

        return array_values(array_filter($calls, static fn(array $call): bool => $subcommand === null || $call[0] === $subcommand));
    }

    /** @return list<string> the daemon each call for an image or a container went to */
    private function daemons(): array
    {
        return array_filter($this->recorded(), static fn(array $call): bool => in_array($call[1], ['image', 'run'], true))
            |> (static fn(array $calls): array => array_column($calls, 0))
            |> array_unique(...)
            |> array_values(...);
    }

    /** @return list<non-empty-list<string>> every Docker call, its first entry the client's DOCKER_HOST */
    private function recorded(): array
    {
        $log = $this->directory . '/docker.log';
        $calls = is_file($log) ? explode("\0\n\0", (string) file_get_contents($log)) : [];

        return array_map(static fn(string $call): array => explode("\0", $call), array_filter($calls) |> array_values(...));
    }

    /** @return list<string> */
    private function onlyRun(): array
    {
        $runs = $this->calls('run');
        self::assertCount(1, $runs);

        return $runs[0];
    }

    /**
     * @param list<string> $call
     * @return list<string> every value the call gives the option
     */
    private static function option(array $call, string $option): array
    {
        return array_map(static fn(int $index): string => $call[$index + 1], array_keys($call, $option, true));
    }

    private static function mount(string $path): string
    {
        return 'type=bind,src=' . $path . ',dst=' . $path;
    }
}
