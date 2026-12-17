<?php

declare(strict_types=1);

namespace Baander\Images\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Core\PhpRole;
use Baander\Images\Build\ApplicationImage;
use Baander\Images\Build\BuildOptions;
use Baander\Images\Tests\Support\ApplicationImageExecutor;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessRunner;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use PHPUnit\Framework\TestCase;

final class ApplicationBuildContractTest extends TestCase
{
    private string $source;

    public function testProductionInstallsStandaloneToolingWithoutApplicationDevelopmentDependencies(): void
    {
        $dockerfile = file_get_contents(dirname(__DIR__, 3) . '/Dockerfile');
        $production = $dockerfile
            |> (static fn(string $source): string => explode('FROM runtime AS production', $source, 2)[1])
            |> (static fn(string $source): string => explode('FROM production AS worker', $source, 2)[0]);
        self::assertStringContainsString('composer install --no-dev --optimize-autoloader', $production);
        self::assertStringContainsString('composer --working-dir=scripts install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts --no-plugins', $production);
        self::assertStringNotContainsString('composer tooling:autoload', $production);
        self::assertStringContainsString('packages/baander-dev-* packages/baander-*/tests', $production);
    }

    public function testNodeReachesTheDevelopmentTargetsButNotTheDeployedImages(): void
    {
        $stages = self::stages(dirname(__DIR__, 3) . '/Dockerfile');
        foreach (['worker', 'dev-operator'] as $target) {
            for ($stage = $target; isset($stages[$stage]); $stage = $stages[$stage]['parent']) {
                self::assertStringNotContainsString('node-dist', $stages[$stage]['body'], $target . ' inherits Node from ' . $stage);
                self::assertStringNotContainsString('corepack', $stages[$stage]['body'], $target . ' inherits corepack from ' . $stage);
            }
        }
        self::assertSame('runtime', $stages['dev']['parent']);
        self::assertStringContainsString('COPY --from=node-dist /usr/local/bin/node /usr/bin/node', $stages['dev']['body']);
        self::assertStringContainsString('corepack enable', $stages['dev']['body']);
        self::assertSame('dev', $stages['ci']['parent']);
        self::assertSame('dev', $stages['dev-runtime']['parent']);
    }

    public function testDeployedImagesTakeJavaFromTheLinkStageAndInstallNoDebianRuntime(): void
    {
        $stages = self::stages(dirname(__DIR__, 3) . '/Dockerfile');
        foreach (['worker', 'dev-operator'] as $target) {
            for ($stage = $target; isset($stages[$stage]); $stage = $stages[$stage]['parent']) {
                preg_match_all('/apt-get install[^&]*/', $stages[$stage]['body'], $installs);
                self::assertDoesNotMatchRegularExpression(
                    '/\b(openjdk-\d+|default-jre|default-jdk|libbluray-bdj)\b/',
                    implode("\n", $installs[0]),
                    $target . ' installs a Debian Java package in ' . $stage,
                );
                self::assertNotSame('builder-java-runtime', $stage, $target . ' inherits the JDK stage');
            }
        }
        self::assertSame('base', $stages['builder-java-runtime']['parent']);
        self::assertStringContainsString('openjdk-21-jdk-headless', $stages['builder-java-runtime']['body']);
        self::assertStringContainsString('java-runtime-gate link ', $stages['builder-java-runtime']['body']);
        self::assertStringContainsString('COPY --from=builder-java-runtime /opt/baander/java /opt/baander/java', $stages['worker']['body']);
        self::assertStringContainsString('java-runtime-gate image ', $stages['worker']['body']);
    }

    public function testDeployedImagesShipTheRebuiltLibblurayAndCheckItWithTheDiscLibraryGate(): void
    {
        $stages = self::stages(dirname(__DIR__, 3) . '/Dockerfile');

        // The rebuild upgrades the libbluray2 the runtime package list already
        // installed: dpkg sorts its version above the stock package, so the
        // list's install must come first and the rebuild's after it.
        $base = $stages['base']['body'];
        self::assertStringContainsString('COPY --from=builder-libbluray', $base, 'base takes the rebuilt libbluray packages from the builder');
        self::assertSame(1, preg_match('/apt-get install[^&]*libbluray2_\*\.deb/', $base, $rebuiltInstall, PREG_OFFSET_CAPTURE), 'base installs exactly one copied libbluray2 package');
        self::assertSame(
            1,
            preg_match('/grep [^|\n]*ffmpeg-runtime-packages\.txt[^|\n]*\|[^\n]*apt-get install/', $base, $runtimeInstall, PREG_OFFSET_CAPTURE),
            'base installs the FFmpeg runtime packages from the list',
        );
        self::assertGreaterThan($runtimeInstall[0][1], $rebuiltInstall[0][1], 'base installs the rebuilt libbluray2 after the FFmpeg runtime packages');

        self::assertSame(1, preg_match('/apt-get install[^&]*libbluray-dev_\*\.deb/', $stages['builder-disc-probe']['body']), 'builder-disc-probe compiles against the rebuilt libbluray-dev');

        $runtime = $stages['runtime']['body'];
        self::assertStringContainsString('COPY scripts/disc-library-gate.sh /usr/local/bin/disc-library-gate', $runtime);
        self::assertStringContainsString('disc-library-gate image', $runtime);

        // The list states what the image ships: the library every disc
        // consumer links, and the two decryption packages libbluray resolves
        // by name for a protected disc.
        $packages = file(dirname(__DIR__, 3) . '/docker/ffmpeg/runtime-packages.txt', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertContains('libbluray2', $packages);
        self::assertContains('libaacs0', $packages);
        self::assertContains('libbdplus0', $packages);
    }

    public function testFfmpegAndLibblurayEnterAfterThePhpSwooleAndTsduckBuildersBranchOff(): void
    {
        $dockerfile = dirname(__DIR__, 3) . '/Dockerfile';
        $stages = self::stages($dockerfile);
        self::assertSame('php-base', $stages['toolchain']['parent']);
        foreach (['builder-php', 'builder-swoole', 'builder-tsduck', 'base'] as $stage) {
            self::assertSame('toolchain', $stages[$stage]['parent'], $stage . ' builds on the toolchain stage');
        }
        // A builder that inherited FFmpeg or libbluray would rebuild on every change to either.
        self::assertDoesNotMatchRegularExpression('/ffmpeg|bluray/i', $stages['toolchain']['body']);
        self::assertSame(1, preg_match_all('/^FROM php:/m', (string) file_get_contents($dockerfile)), 'one stage pulls the PHP image');
    }

    public function testEveryPhpRoleTheCodeStartsIsOneEntryOfTheRoleList(): void
    {
        $roles = require dirname(__DIR__, 3) . '/docker/php/roles.php';

        self::assertEqualsCanonicalizing(array_column(PhpRole::cases(), 'value'), array_keys($roles));
        foreach ($roles as $name => $role) {
            self::assertSame(['extensions', 'opcache'], array_keys($role), $name);
            self::assertTrue(array_is_list($role['extensions']) && array_all($role['extensions'], static fn(mixed $extension): bool => is_string($extension)), $name);
            self::assertIsBool($role['opcache'], $name);
        }
        self::assertSame(['extensions' => ['sockets', 'swoole', 'zip'], 'opcache' => false], $roles[PhpRole::LogAgent->value]);
        // phpredis is built against igbinary and refuses to load without it.
        self::assertSame(['extensions' => ['igbinary', 'pcntl', 'pdo_pgsql', 'redis'], 'opcache' => true], $roles[PhpRole::WorkerSupervisor->value]);
        self::assertSame(['extensions' => ['pcntl'], 'opcache' => true], $roles[PhpRole::NativeManager->value]);
        self::assertSame(['extensions' => ['igbinary', 'pcntl', 'redis'], 'opcache' => true], $roles[PhpRole::Autoscaler->value]);
        self::assertSame(['extensions' => ['pdo_pgsql'], 'opcache' => true], $roles[PhpRole::LeaseAgent->value]);
    }

    /**
     * A role's process reads its role ini alone, so every stage of an image with PHP that changes
     * php.ini or conf.d writes the role inis again afterwards.
     */
    public function testEveryImageWritesTheRoleInisAfterItsLastPhpConfigurationChange(): void
    {
        $stages = self::stages(dirname(__DIR__, 3) . '/Dockerfile');
        $generator = 'RUN php /opt/baander/php/role-inis.php ' . PhpRole::DIRECTORY . "\n";
        self::assertStringContainsString('COPY docker/php/roles.php docker/php/role-inis.php /opt/baander/php/', $stages['runtime']['body']);
        foreach (['worker', 'dev-operator', 'dev', 'ci', 'dev-runtime'] as $target) {
            for ($stage = $target; isset($stages[$stage]); $stage = $stages[$stage]['parent']) {
                preg_match_all('#(?:^COPY\s.*\s|\scp\s.*\s|>\s*)/usr/local/etc/php/(?:conf\.d/|php\.ini\b)#m', $stages[$stage]['body'], $writes, PREG_OFFSET_CAPTURE);
                $written = array_column($writes[0], 1);
                if ($written !== []) {
                    self::assertGreaterThan(max($written), strrpos($stages[$stage]['body'], $generator), $target . ' changes its PHP configuration in ' . $stage . ' after the role inis');
                }
            }
        }
        $generating = array_filter($stages, static fn(array $stage): bool => str_contains($stage['body'], $generator)) |> array_keys(...);
        self::assertSame(['runtime', 'dev', 'production', 'ci', 'dev-runtime'], $generating);
        self::assertStringContainsString("for options in '' '" . implode(' ', PhpRole::LogAgent->arguments()) . "'; do", $stages['runtime']['body'], 'The log viewer gate runs under the log agent role ini too.');
    }

    public function testTheApplicationImageAsksTheRunningServerWhetherItIsReady(): void
    {
        $stages = self::stages(dirname(__DIR__, 3) . '/Dockerfile');
        self::assertSame(1, preg_match('/^HEALTHCHECK (.+) \\\\\n\s+CMD (\[.+\])$/m', $stages['production']['body'], $healthcheck));
        self::assertSame('--interval=30s --timeout=5s --start-period=60s --retries=3', $healthcheck[1]);
        $probe = json_decode($healthcheck[2], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['curl', '--fail', '--silent', '--show-error', '--noproxy', '*', '--max-time', '4', 'http://127.0.0.1:9501/ready'], $probe);
        // curl gives up before Docker's 5 s timeout kills it, so a hung server reads as a failed probe.
        self::assertLessThan(5, (int) $probe[array_search('--max-time', $probe, true) + 1]);
        foreach (['worker', 'dev-operator'] as $target) {
            self::assertStringContainsString("\nHEALTHCHECK NONE\n", $stages[$target]['body'], $target);
        }
    }

    /** @return array<string, array{parent: string, body: string}> */
    private static function stages(string $dockerfile): array
    {
        $parts = preg_split('/^FROM\s+(\S+)\s+AS\s+(\S+)\s*$/m', (string) file_get_contents($dockerfile), flags: PREG_SPLIT_DELIM_CAPTURE);
        $stages = [];
        for ($index = 1; $index + 2 < count($parts); $index += 3) {
            $stages[$parts[$index + 1]] = ['parent' => $parts[$index], 'body' => $parts[$index + 2]];
        }

        return $stages;
    }

    protected function setUp(): void
    {
        $this->source = sys_get_temp_dir() . '/baander.app-build-contract-' . bin2hex(random_bytes(8));
        mkdir($this->source . '/packages/baander-configuration/resources', 0700, true);
    }

    protected function tearDown(): void
    {
        $file = $this->source . '/packages/baander-configuration/resources/application-layout.json';
        if (is_file($file)) {
            unlink($file);
        }
        foreach (glob($this->source . '/*.fixture') ?: [] as $fixture) {
            unlink($fixture);
        }
        foreach (['/packages/baander-configuration/resources', '/packages/baander-configuration', '/packages', ''] as $suffix) {
            rmdir($this->source . $suffix);
        }
    }

    public function testSelectedSourceWithoutVendorSuppliesBuildLayoutAndMetadata(): void
    {
        $this->layout('/srv/baander');
        $executor = new ApplicationImageExecutor('/srv/baander');
        $builder = $this->builder($executor);
        self::assertSame('sha256:' . str_repeat('a', 64), $builder->build($this->source, 'ci', 'revision', 'baander-build:qualification'));
        $arguments = $executor->commands[0]->argv;
        self::assertContains('APP_HOME=/srv/baander', $arguments);
        self::assertContains('org.baander.application-layout={"version":1,"root":"/srv/baander"}', $arguments);
        self::assertContains('BAANDER_SOURCE_REVISION=revision', $arguments);
        self::assertSame($this->source, end($arguments));
        self::assertFileDoesNotExist($this->source . '/vendor/autoload.php');
    }

    public function testMissingSourceLayoutFailsBeforeDockerBuild(): void
    {
        $executor = new ApplicationImageExecutor('/srv/baander');
        try {
            $this->builder($executor)->build($this->source, 'ci', 'revision', 'baander-build:qualification');
            self::fail('Missing source layout was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('configuration', $error->getMessage());
            self::assertSame([], $executor->commands);
        }
    }

    public function testIncompatibleBuiltImageIsRejectedBeforeReturningItsIdentity(): void
    {
        $this->layout('/srv/baander');
        $this->expectExceptionMessage('layout');
        $this->builder(new ApplicationImageExecutor('/wrong-root'))->build($this->source, 'worker', 'revision', 'baander-build:qualification');
    }

    public function testBuildxPreservesTagsCacheAndSelectedHelperSource(): void
    {
        $this->layout('/srv/baander');
        $executor = new ApplicationImageExecutor('/srv/baander');
        $this->builder($executor)->build($this->source, 'dev-operator', 'revision', 'baander-build:qualification', options: new BuildOptions(
            buildx: true,
            additionalTags: ['baander-build:latest'],
            cacheFrom: ['type=local,src=/tmp/cache'],
            cacheTo: ['type=local,dest=/tmp/cache,mode=max'],
        ));
        $arguments = $executor->commands[0]->argv;
        self::assertContains('buildx', $arguments);
        self::assertContains('--load', $arguments);
        self::assertContains('baander-build:latest', $arguments);
        self::assertContains('type=local,src=/tmp/cache', $arguments);
        self::assertContains('type=local,dest=/tmp/cache,mode=max', $arguments);
        self::assertContains('OPERATOR_HELPER_IMAGE=registry.baander.app/docker:qualification', $arguments);
        self::assertContains('FFMPEG_IMAGE=registry.baander.app/ffmpeg:qualification', $arguments);
    }

    public function testNamedBuilderIsConfirmedOnTheCapturedDaemonBeforeTheBuildSelectsIt(): void
    {
        $this->layout('/srv/baander');
        $executor = new ApplicationImageExecutor('/srv/baander');
        $this->builder($executor)->build($this->source, 'ci', 'revision', 'baander-build:qualification', options: new BuildOptions(
            buildx: true,
            cacheTo: ['type=local,dest=/tmp/cache,mode=max'],
            builder: 'baander-ci',
        ));
        self::assertSame(['--host', 'unix:///run/docker.sock', 'buildx', 'inspect', 'baander-ci'], array_slice($executor->commands[0]->argv, 1));
        self::assertSame(['--host', 'unix:///run/docker.sock', 'buildx', 'build', '--builder', 'baander-ci', '--load'], array_slice($executor->commands[1]->argv, 1, 7));
        self::assertCount(1, array_keys($executor->commands[1]->argv, '--builder', true));
    }

    public function testUnconfirmedNamedBuilderNeverBuilds(): void
    {
        $this->layout('/srv/baander');
        $executor = new ApplicationImageExecutor('/srv/baander');
        $executor->builderDriver = 'remote';
        try {
            $this->builder($executor)->build($this->source, 'ci', 'revision', 'baander-build:qualification', options: new BuildOptions(buildx: true, builder: 'baander-ci'));
            self::fail('A remote builder was accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('docker-container driver', $error->getMessage());
        }
        self::assertCount(1, $executor->commands);
    }

    public function testNamedBuilderRequiresBuildx(): void
    {
        $this->expectExceptionMessage('buildx');
        new BuildOptions(builder: 'baander-ci');
    }

    public function testCommandThreadsAnExplicitBuilderToTheBuild(): void
    {
        $this->layout('/srv/baander');
        $docker = $this->source . '/docker-builder.fixture';
        $calls = $this->source . '/calls.fixture';
        file_put_contents($docker, '#!' . PHP_BINARY . "\n" . <<<'PHP'
<?php
file_put_contents(getenv('BAANDER_BUILD_FIXTURE_CALLS'), json_encode(array_slice($argv, 1)) . "\n", FILE_APPEND);
if (in_array('info', $argv, true)) {
    echo '{"ID":"build-fixture"}';
} elseif (array_slice($argv, 3, 2) === ['buildx', 'inspect']) {
    echo "Name:          baander-ci\nDriver:        docker-container\n\nNodes:\nName:          baander-ci0\nEndpoint:      unix:///run/baander-build-fixture.sock\n";
} elseif (in_array('inspect', $argv, true)) {
    echo json_encode([['Id' => 'sha256:' . str_repeat('b', 64), 'Config' => [
        'Env' => ['APP_HOME=/srv/baander'], 'WorkingDir' => '/srv/baander',
        'Labels' => ['org.baander.application-layout' => '{"version":1,"root":"/srv/baander"}'],
    ]]]);
}
PHP);
        chmod($docker, 0700);
        $environment = ['BAANDER_DOCKER_EXECUTABLE' => $docker, 'DOCKER_HOST' => 'unix:///run/baander-build-fixture.sock', 'BAANDER_BUILD_FIXTURE_CALLS' => $calls, 'BUILDX_BUILDER' => 'foreign'];
        $executor = new EngineExecutor(new ExecutionContext($environment));
        try {
            $result = $executor->run(new ProcessSpec(
                [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/build-application.php', '--source', $this->source, '--buildx', '--builder', 'baander-ci',
                    '--target', 'ci', '--tag', 'baander:qualification', '--cache-to', 'type=local,dest=/tmp/cache,mode=max'],
                environment: $environment,
            ), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
        self::assertSame(0, $result->exitCode, $result->stderr);
        $arguments = array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($calls, FILE_IGNORE_NEW_LINES));
        self::assertContains(['--host', 'unix:///run/baander-build-fixture.sock', 'buildx', 'inspect', 'baander-ci'], $arguments);
        $builds = array_values(array_filter($arguments, static fn(array $call): bool => array_slice($call, 2, 2) === ['buildx', 'build']));
        self::assertCount(1, $builds);
        self::assertSame(['buildx', 'build', '--builder', 'baander-ci', '--load'], array_slice($builds[0], 2, 5));
    }

    public function testRuntimeEntrypointsUseSelectedRootArgumentsAndReplaceTheirShell(): void
    {
        $php = $this->source . '/php.fixture';
        file_put_contents($php, '#!/bin/sh' . "\nprintf '%s\\n' \"$$\" \"$@\"\n");
        chmod($php, 0700);
        symlink($php, $this->source . '/php');
        try {
            foreach ([
                'web' => ['/srv/baander/bin/console', 'app:serve', '--no-interaction', '--qualification'],
                'worker' => [...PhpRole::WorkerSupervisor->arguments(), '/srv/baander/bin/worker-supervisor.php', '--qualification'],
                'operator' => ['/srv/baander/bin/worker-deployment.php', '--qualification'],
            ] as $role => $expected) {
                $script = dirname(__DIR__, 3) . '/docker/general/start-' . $role . '.sh';
                $result = new ProcessRunner()->run(new ProcessSpec(
                    ['/bin/sh', '-c', 'echo $$; exec /bin/sh "$1" --qualification', 'entrypoint', $script],
                    environment: ['PATH' => $this->source . ':/usr/bin:/bin', 'APP_HOME' => '/srv/baander', 'APP_ENV' => 'prod'],
                ));
                self::assertSame(0, $result->exitCode);
                $lines = explode("\n", trim($result->stdout));
                self::assertSame($lines[0], $lines[1], $role . ' must preserve PID 1 through exec.');
                self::assertSame($expected, array_slice($lines, 2));
            }
        } finally {
            unlink($this->source . '/php');
        }
    }

    public function testSupportedCommandExportsValidatedImmutableComposeInputs(): void
    {
        $this->layout('/srv/baander');
        $docker = $this->source . '/docker.fixture';
        file_put_contents($docker, '#!' . PHP_BINARY . "\n" . <<<'PHP'
<?php
if (in_array('info', $argv, true)) {
    echo '{"ID":"build-fixture"}';
} elseif (in_array('inspect', $argv, true)) {
    echo json_encode([['Id' => 'sha256:' . str_repeat('b', 64), 'Config' => [
        'Env' => ['APP_HOME=/srv/baander'], 'WorkingDir' => '/srv/baander',
        'Labels' => ['org.baander.application-layout' => '{"version":1,"root":"/srv/baander"}'],
    ]]]);
} elseif (!in_array('APP_HOME=/srv/baander', $argv, true)) {
    exit(11);
}
PHP);
        chmod($docker, 0700);
        $environmentFile = $this->source . '/compose.fixture';
        $result = new ProcessRunner()->run(new ProcessSpec(
            [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/build-application.php', '--source', $this->source,
                '--target', 'dev', '--tag', 'baander:qualification', '--compose-env', $environmentFile],
            environment: ['BAANDER_DOCKER_EXECUTABLE' => $docker, 'DOCKER_HOST' => 'unix:///run/baander-build-fixture.sock'],
        ));
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('BAANDER_APPLICATION_IMAGE=sha256:' . str_repeat('b', 64) . "\nAPP_HOME=/srv/baander\n", file_get_contents($environmentFile));
    }

    public function testImageInspectionMustContainExactlyOneImage(): void
    {
        $this->layout('/srv/baander');
        $executor = new ApplicationImageExecutor('/srv/baander');
        $executor->imageEntries = 2;
        $this->expectExceptionMessage('exactly one image');
        $this->builder($executor)->build($this->source, 'worker', 'revision', 'baander-build:qualification');
    }

    public function testFailedCommandRetainsItsBuildLogAndReportsItsPath(): void
    {
        $this->layout('/srv/baander');
        $docker = $this->source . '/docker-failure.fixture';
        file_put_contents($docker, '#!' . PHP_BINARY . "\n" . <<<'PHP'
<?php
if (in_array('info', $argv, true)) {
    echo '{"ID":"build-fixture"}';
} else {
    fwrite(STDERR, "qualification build failure\n");
    exit(9);
}
PHP);
        chmod($docker, 0700);
        $result = new ProcessRunner()->run(new ProcessSpec(
            [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/build-application.php', '--source', $this->source, '--target', 'dev', '--tag', 'baander:qualification'],
            environment: ['BAANDER_DOCKER_EXECUTABLE' => $docker, 'DOCKER_HOST' => 'unix:///run/baander-build-fixture.sock'],
        ));
        self::assertSame(9, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertMatchesRegularExpression('~See (/[^\s]+/build\.log)~', $result->stderr);
        preg_match('~See (/[^\s]+/build\.log)~', $result->stderr, $matches);
        $log = $matches[1];
        try {
            self::assertStringStartsWith("qualification build failure\n", $result->stderr);
            self::assertSame(1, substr_count($result->stderr, $log));
            self::assertStringContainsString('qualification build failure', file_get_contents($log));
            $logEntries = array_diff($log |> dirname(...) |> scandir(...), ['.', '..']);
            self::assertSame(['build.log'], array_values($logEntries));
        } finally {
            unlink($log);
            rmdir(dirname($log));
        }
    }

    public function testRequestedLogReplacesTheEarlierRunsAndOutlivesBothOutcomes(): void
    {
        $this->layout('/srv/baander');
        $docker = $this->source . '/docker-log.fixture';
        file_put_contents($docker, '#!' . PHP_BINARY . "\n" . <<<'PHP'
<?php
if (in_array('info', $argv, true)) {
    echo '{"ID":"build-fixture"}';
} elseif (in_array('inspect', $argv, true)) {
    echo json_encode([['Id' => 'sha256:' . str_repeat('b', 64), 'Config' => [
        'Env' => ['APP_HOME=/srv/baander'], 'WorkingDir' => '/srv/baander',
        'Labels' => ['org.baander.application-layout' => '{"version":1,"root":"/srv/baander"}'],
    ]]]);
} else {
    fwrite(STDERR, getenv('BAANDER_BUILD_FIXTURE_OUTPUT') . "\n");
    exit((int) getenv('BAANDER_BUILD_FIXTURE_EXIT'));
}
PHP);
        chmod($docker, 0700);
        $log = $this->source . '/build-log.fixture';
        $temporary = $this->source . '/temporary';
        mkdir($temporary, 0700);
        $executor = new EngineExecutor(new ExecutionContext([]));
        $build = fn(string $output, int $exit): ProcessResult => $executor->run(new ProcessSpec(
            [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/build-application.php', '--source', $this->source,
                '--target', 'dev', '--tag', 'baander:qualification', '--log', $log],
            environment: ['BAANDER_DOCKER_EXECUTABLE' => $docker, 'DOCKER_HOST' => 'unix:///run/baander-build-fixture.sock',
                'TMPDIR' => $temporary, 'BAANDER_BUILD_FIXTURE_OUTPUT' => $output, 'BAANDER_BUILD_FIXTURE_EXIT' => (string) $exit],
        ), new CompletionPolicy(null));
        try {
            $passed = $build('qualification build output', 0);
            self::assertSame(0, $passed->exitCode, $passed->stderr);
            self::assertSame("qualification build output\n", file_get_contents($log));
            self::assertSame(['.', '..'], scandir($temporary));

            $failed = $build('qualification build failure', 9);
            self::assertSame(9, $failed->exitCode);
            self::assertStringStartsWith("qualification build failure\n", $failed->stderr);
            self::assertSame(1, substr_count($failed->stderr, 'See ' . $log));
            self::assertSame("qualification build failure\n", file_get_contents($log));
            self::assertSame(['.', '..'], scandir($temporary));
        } finally {
            $executor->close();
            rmdir($temporary);
        }
    }

    private function layout(string $root): void
    {
        file_put_contents($this->source . '/packages/baander-configuration/resources/application-layout.json', json_encode(['version' => 1, 'root' => $root], JSON_THROW_ON_ERROR));
    }

    private function builder(ApplicationImageExecutor $executor): ApplicationImage
    {
        return new ApplicationImage(new Client($executor, new Target('/usr/bin/docker', 'unix:///run/docker.sock', 'qualification', null, null), []), ToolingConfiguration::resolve(['images' => ['operatorHelper' => ['reference' => 'registry.baander.app/docker:qualification'], 'ffmpeg' => ['reference' => 'registry.baander.app/ffmpeg:qualification']]])->images);
    }
}
