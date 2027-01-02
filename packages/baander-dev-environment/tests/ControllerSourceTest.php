<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\Deployment\Database\Pooler;
use Baander\DevEnvironment\Controller\ControllerPayload;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Runtime\ComposeRuntime;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\Tests\Support\GatewayDockerState;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The real controller as it runs from the source of a release: tracked files, and no vendor directory. */
final class ControllerSourceTest extends TestCase
{
    private const array PACKAGES = ['configuration', 'containers', 'core', 'deployment', 'dev-environment', 'filesystem', 'images', 'process'];

    private string $root;
    private string $source;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-controller-source-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->root);
        $this->source = $this->root . '/source';
        $repository = dirname(__DIR__, 3);
        foreach (self::PACKAGES as $package) {
            foreach (['src', 'resources'] as $directory) {
                $this->copy($repository . '/packages/baander-' . $package . '/' . $directory, $this->source . '/packages/baander-' . $package . '/' . $directory);
            }
            copy($repository . '/packages/baander-' . $package . '/composer.json', $this->source . '/packages/baander-' . $package . '/composer.json');
        }
        $this->copy($repository . '/docker/dev', $this->source . '/docker/dev');
        mkdir($this->source . '/scripts');
        copy($repository . '/scripts/dev-environment.php', $this->source . '/scripts/dev-environment.php');
        file_put_contents($this->source . '/Dockerfile', 'ARG APP_HOME');
    }

    protected function tearDown(): void
    {
        Collector::remove($this->root);
    }

    public function testTheControllerRunsWithoutAVendorDirectory(): void
    {
        $result = $this->php([$this->source . '/scripts/dev-environment.php', '--help']);
        self::assertSame([0, ''], [$result->exitCode, $result->stderr]);
        self::assertStringContainsString('Manage isolated Baander development instances.', $result->stdout);
    }

    /** What is loaded only now and then, as on a failure, would otherwise show a missing class then. */
    public function testTheControllerUsesNothingThatItsPackagesAndPhpDoNotBring(): void
    {
        $names = [__DIR__ . '/Fixtures/controller-names.php', $this->source];
        self::assertSame('', $this->php($names)->stdout);

        file_put_contents($this->source . '/packages/baander-process/src/Later.php', <<<'PHP'
            <?php
            use Composer\Semver\Semver;
            return static fn(): bool => Semver::satisfies('1.0', '^1') && \League\Config\missing();
            PHP);
        self::assertSame(
            "packages/baander-process/src/Later.php: Composer\\Semver\\Semver\npackages/baander-process/src/Later.php: League\\Config\\missing\n",
            $this->php($names)->stdout,
        );
    }

    public function testARequirementThatNeedsAVendorDirectoryStopsTheController(): void
    {
        $path = $this->source . '/packages/baander-process/composer.json';
        $manifest = AtomicFile::readJson($path);
        $manifest['require']['composer/semver'] = '^3.6';
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $result = $this->php([$this->source . '/scripts/dev-environment.php', '--help']);
        self::assertSame(255, $result->exitCode);
        self::assertStringContainsString('baander/process requires composer/semver', $result->stdout . $result->stderr);
    }

    /**
     * The controller that the automatic updates run does not know the variable that this release
     * gives its pooler. The host has no certificates here, so the start ends at the gateway.
     */
    public function testAReleaseIsRenderedByItsOwnCode(): void
    {
        $pooler = $this->source . '/packages/baander-deployment/src/Database/Pooler.php';
        $code = (string) file_get_contents($pooler);
        $variable = 'EnvironmentVariable::BAANDER_POOLER_USER => $user,';
        $changed = str_replace($variable, "'BAANDER_OF_THIS_RELEASE' => '24', " . $variable, $code);
        self::assertNotSame($code, $changed);
        file_put_contents($pooler, $changed);

        $store = new InstanceStateStore($this->root . '/state');
        $instance = $this->instance($store, ['phase' => 'blocked']);
        $instance['prepared_release'] = DevelopmentCommandExecutor::release(['revision' => 'new', 'source' => $this->source], $instance);
        $store->save('persistent', $instance);
        GatewayDockerState::seedNetwork($store->root, [
            'Name' => ComposeRuntime::networkName($instance), 'Id' => 'private', 'Labels' => ['app.baander.development.owner' => 'persistent'],
            'IPAM' => ['Config' => [['Subnet' => '172.29.30.0/24', 'Gateway' => '172.29.30.1']]],
        ]);

        $result = $this->php([dirname(__DIR__, 3) . '/scripts/dev-environment.php', '--state-root', $store->root, 'update', '--instance', 'persistent', '--automatic']);
        self::assertSame(1, $result->exitCode, $result->stderr);
        self::assertSame('Run explicit host certificate setup before starting the gateway.', $store->load('persistent')['failure_cause'] ?? null, $result->stderr);
        $compose = AtomicFile::readJson($store->directory('persistent') . '/compose.json');
        self::assertSame('24', $compose['services'][Pooler::SERVICE]['environment']['BAANDER_OF_THIS_RELEASE']);
    }

    /** From the revision on the remote to the release's own build command, with the real code on both sides. */
    public function testANewRevisionIsBuiltByItsOwnCode(): void
    {
        $request = $this->source . '/packages/baander-images/src/Build/BuildRequest.php';
        $argument = "'--build-arg', 'APP_HOME='";
        $code = (string) file_get_contents($request);
        file_put_contents($request, str_replace($argument, "'--build-arg', 'OF_THIS_RELEASE=1', " . $argument, $code, $changed));
        self::assertSame(1, $changed);
        // The settings that are saved with the instance have the pin of the code that decides.
        $defaults = $this->source . '/packages/baander-configuration/resources/tooling-defaults.json';
        $settings = AtomicFile::readJson($defaults);
        $settings['images']['ffmpeg']['reference'] = 'registry.baander.app/transcoder:of-this-release';
        file_put_contents($defaults, json_encode($settings, JSON_THROW_ON_ERROR));
        $revision = $this->commit($this->source);

        $store = new InstanceStateStore($this->root . '/state');
        $store->save('persistent', $this->instance($store, ['phase' => 'stopped', 'repository' => $this->source]));
        $result = $this->php([dirname(__DIR__, 3) . '/scripts/dev-environment.php', '--state-root', $store->root, 'update', '--instance', 'persistent', '--automatic']);

        $builds = array_values(array_filter(GatewayDockerState::calls($store->root), static fn(array $call): bool => $call[0] === 'build'));
        self::assertCount(1, $builds, $result->stderr);
        self::assertContains('OF_THIS_RELEASE=1', $builds[0]);
        self::assertContains('FFMPEG_IMAGE=registry.baander.app/transcoder:of-this-release', $builds[0]);
        // The stand-in for Docker builds no images.
        $saved = $store->load('persistent') ?? [];
        self::assertSame(['preparation_failed', $revision], [$saved['phase'], $saved['failed_revision']]);
        self::assertStringStartsWith('docker exited with status 79.', $saved['failure_cause']);
    }

    /** The release behind it was never tried, so the former controller may take the same one. */
    public function testThreeTimesWithoutTheSourceOfAReleaseSelectTheFormerController(): void
    {
        $remote = $this->root . '/remote';
        mkdir($remote);
        $this->commit($remote);
        mkdir($this->root . '/bin');
        file_put_contents($this->root . '/bin/git', "#!/bin/sh\n[ \"$1\" = archive ] && { echo 'No space left on device' >&2; exit 128; }\nPATH=\${PATH#*:} exec git \"$@\"\n");
        chmod($this->root . '/bin/git', 0700);

        $store = new InstanceStateStore($this->root . '/state');
        $instance = $this->instance($store, ['phase' => 'ready', 'running_revision' => 'old', 'repository' => $remote, 'readiness' => ['web_ready' => true]]);
        AtomicFile::writeJson($instance['compose_file'] = $store->directory('persistent') . '/compose.json', ['services' => []]);
        $store->save('persistent', $instance);
        $payload = new ControllerPayload($store->root);
        $former = $payload->publish($this->source);
        $selected = $payload->publish($this->source);
        foreach ([$selected, $selected, $selected, $former] as $generation) {
            $result = $this->php([$payload->launcher(), '--state-root', $store->root, 'update', '--instance', 'persistent', '--automatic'], ['PATH' => $this->root . '/bin:' . getenv('PATH')]);
            self::assertSame([128, $generation], [$result->exitCode, $payload->selectedGeneration()], $result->stderr);
            self::assertStringContainsString('The source of the next release could not be written', $result->stderr);
            $saved = $store->load('persistent') ?? [];
            self::assertSame(['ready', 'old', null], [$saved['phase'], $saved['running_revision'], $saved['failed_revision'] ?? null]);
            self::assertSame(['.', '..'], scandir($store->directory('persistent') . '/builds'));
        }
    }

    /** @return iterable<string,array{string,string,int,string}> */
    public static function brokenHandovers(): iterable
    {
        yield 'it ends on an error' => ['bin2hex(random_bytes(16))', 'bin2hex(16)', 255, 'bin2hex(): Argument #1'];
        $option = ['\'--handover\', $id', '\'--hand-over\', $id', 1, 'ended with status 2 before it accepted the handover'];
        yield 'it uses a wrong option' => $option;
        $version = AtomicFile::readJson(dirname(__DIR__) . '/resources/controller-contract.json')['version'];
        // A person installed it with the first release of the contract, and every later one runs under it.
        yield 'the launcher is the first one of the contract' => [...$option, __DIR__ . '/Fixtures/controller-launcher-' . $version . '.php'];
    }

    /** The release that mends the handover starts through the former controller, which needs no person. */
    #[DataProvider('brokenHandovers')]
    public function testAControllerThatCannotHandAReleaseOverGivesWayToTheFormerOne(string $code, string $broken, int $status, string $reason, ?string $launcher = null): void
    {
        $revision = $this->commit($this->source);
        $store = new InstanceStateStore($this->root . '/state');
        $instance = $this->instance($store, ['phase' => 'ready', 'running_revision' => 'old', 'repository' => $this->source, 'readiness' => ['web_ready' => true]]);
        AtomicFile::writeJson($instance['compose_file'] = $store->directory('persistent') . '/compose.json', ['services' => []]);
        $store->save('persistent', $instance);
        $payload = new ControllerPayload($store->root);
        $former = $payload->publish($this->source);
        if ($launcher !== null) {
            self::assertTrue(copy($launcher, $payload->launcher()));
        }
        $payload->replace($this->source, 'broken');
        $selected = $payload->selectedGeneration();
        self::assertNotSame($former, $selected);
        $path = $store->root . '/controller/generations/' . $selected . '/packages/baander-dev-environment/src/Release/ReleaseHandover.php';
        file_put_contents($path, str_replace($code, $broken, (string) file_get_contents($path), $changed));
        self::assertSame(1, $changed);
        $tick = fn(): ProcessResult => $this->php([$payload->launcher(), '--state-root', $store->root, 'update', '--instance', 'persistent', '--automatic']);
        $faults = $store->root . '/controller/unfinished';
        foreach (range(1, 3) as $count) {
            $result = $tick();
            self::assertSame([$status, $selected], [$result->exitCode, $payload->selectedGeneration()], $result->stderr);
            $saved = $store->load('persistent') ?? [];
            self::assertStringContainsString($reason, $saved['failure_cause']);
            self::assertSame(['ready', 'old', null], [$saved['phase'], $saved['running_revision'], $saved['failed_revision'] ?? null]);
            self::assertSame(['.', '..'], scandir($store->directory('persistent') . '/builds'));
            if ($count < 3) {
                $store->save('persistent', [...$saved, 'next_check_at' => microtime(true) + 300]);
                self::assertSame(0, $tick()->exitCode);
                $store->save('persistent', $saved);
            }
            self::assertSame($count, strlen((string) file_get_contents($faults)), 'A check with nothing to do says nothing about the handover.');
        }
        foreach (['', '.'] as $fault) {
            file_put_contents($faults, $fault, FILE_APPEND);
            $result = $tick();
            self::assertSame($former, $payload->selectedGeneration());
            // The stand-in for Docker builds no images.
            $saved = $store->load('persistent');
            self::assertSame(['preparation_failed', $revision], [$saved['phase'], $saved['failed_revision']], $result->stderr);
            self::assertFileDoesNotExist($faults, 'The release accepted the handover.');
            $revision = $this->commit($this->source);
        }
    }

    /** Commits a directory as `master` and returns the revision. */
    private function commit(string $directory): string
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(30, ProcessEnvironment::clean(), $directory));
        foreach ([
            ['init', '--quiet', '--initial-branch=master'],
            ['add', '--all'],
            ['-c', 'user.name=Ghita Nørby', '-c', 'user.email=ghita@baander.app', 'commit', '--quiet', '--allow-empty', '--message=next'],
        ] as $arguments) {
            $executor->run(new ProcessSpec(['git', ...$arguments]));
        }
        return trim($executor->run(new ProcessSpec(['git', 'rev-parse', 'HEAD']))->stdout);
    }

    /** @return iterable<string,array{string,string,int}> */
    public static function faultsOfAController(): iterable
    {
        yield 'its code breaks' => ['packages/baander-dev-environment/src/Cli.php', '<?php namespace Baander\DevEnvironment; final class Cli {}', 255];
        yield 'it cannot read its own settings' => ['packages/baander-configuration/resources/tooling-defaults.json', '{"version": 1}', 1];
        yield 'a part of it is missing' => ['packages/baander-configuration/resources/tooling-defaults.json', '', 1];
    }

    #[DataProvider('faultsOfAController')]
    public function testAControllerThatDoesNotWorkGivesWayToTheFormerOne(string $file, string $content, int $status): void
    {
        $store = new InstanceStateStore($this->root . '/state');
        $store->save('persistent', $this->instance($store, ['phase' => 'stopped']));
        $store->setEnabled('persistent', false);
        $payload = new ControllerPayload($store->root);
        $former = $payload->publish($this->source);
        $path = $store->root . '/controller/generations/' . $payload->publish($this->source) . '/' . $file;
        $content === '' ? unlink($path) : file_put_contents($path, $content);
        $arguments = [$payload->launcher(), '--state-root', $store->root, 'update', '--instance', 'persistent', '--automatic'];
        foreach ([$status, $status, $status, 0] as $expected) {
            self::assertSame($expected, $this->php($arguments)->exitCode);
        }
        self::assertSame($former, $payload->selectedGeneration());
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function instance(InstanceStateStore $store, array $state): array
    {
        PrivateDirectory::prepare($store->root);
        $docker = $this->root . '/docker';
        file_put_contents($docker, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], " . var_export($store->root, true)
            . ", ...array_slice(\$_SERVER['argv'], 1)];\nrequire " . var_export(__DIR__ . '/Fixtures/activation-gateway-docker.php', true) . ";\n");
        chmod($docker, 0700);
        $store->setEnabled('persistent', true);
        AtomicFile::writeJson($store->directory('persistent') . '/env.json', ['POSTGRES_USER' => 'baander', 'POSTGRES_PASSWORD' => 'secret', 'POSTGRES_DB' => 'baander']);
        return [
            'version' => 1, 'id' => 'persistent', 'kind' => 'persistent', 'repository' => '/disposable/remote', 'project' => $store->project('persistent'),
            'hostname' => 'baander.test', 'docker' => DevelopmentCommandExecutor::target($docker, null), 'initialization' => 'complete',
            'tooling' => ToolingConfiguration::resolve()->toArray(), ...$state,
        ];
    }

    /**
     * @param non-empty-list<string> $arguments
     * @param array<string,string> $environment
     */
    private function php(array $arguments, array $environment = []): ProcessResult
    {
        return new EngineExecutor(ExecutionContext::bounded(60, [...ProcessEnvironment::clean(), ...$environment]))->run(new ProcessSpec([PHP_BINARY, ...$arguments]), new CompletionPolicy(null));
    }

    private function copy(string $source, string $destination): void
    {
        if (!is_dir($source)) {
            return;
        }
        mkdir($destination, 0700, true);
        foreach (array_diff(scandir($source) ?: [], ['.', '..']) as $name) {
            is_dir($source . '/' . $name) ? $this->copy($source . '/' . $name, $destination . '/' . $name) : copy($source . '/' . $name, $destination . '/' . $name);
        }
    }
}
