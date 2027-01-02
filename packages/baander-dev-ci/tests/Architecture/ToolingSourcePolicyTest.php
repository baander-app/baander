<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Architecture;

use Baander\DevCi\Architecture\SourcePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolingSourcePolicyTest extends TestCase
{
    /** @return iterable<string,array{string,string}> */
    public static function forbiddenSources(): iterable
    {
        yield 'native process' => ['<?php proc_open($argv, [], $pipes);', 'process-engine'];
        yield 'qualified native process' => ['<?php \\proc_open($argv, [], $pipes);', 'process-engine'];
        yield 'native alias' => ['<?php use function proc_open as spawn; spawn($argv, [], $pipes);', 'process-engine'];
        yield 'qualified native alias' => ['<?php use function \\shell_exec as spawn; spawn($command);', 'process-engine'];
        yield 'grouped native alias' => ['<?php use function \\{proc_open as spawn, shell_exec}; spawn($argv, [], $pipes);', 'process-engine'];
        yield 'engine construction' => ['<?php new ProcessRunner();', 'process-runner'];
        yield 'aliased engine' => ['<?php use Baander\\Process\\Execution\\ProcessRunner as Runner; new Runner();', 'process-runner'];
        yield 'docker argv' => ['<?php $executor->run(["docker", "ps"]);', 'raw-docker'];
        yield 'absolute docker argv' => ['<?php $executor->run(["/usr/bin/docker", "ps"]);', 'raw-docker'];
        yield 'concatenated docker argv' => ['<?php $executor->run(["doc" . "ker", "ps"]);', 'raw-docker'];
        yield 'docker assignment' => ['<?php $executable = "docker"; $executor->run([$executable, "ps"]);', 'raw-docker'];
        yield 'root path' => ['<?php $path = "/var/www/html/vendor/autoload.php";', 'application-root'];
        yield 'concatenated root' => ['<?php $path = "/var/www/" . "html/bin/console";', 'application-root'];
        yield 'application image' => ['<?php $image = "martinjuul/baander-app:latest";', 'default-image'];
        yield 'browser image' => ['<?php $image = "mcr.microsoft.com/playwright:v1.60.0-noble";', 'default-image'];
        yield 'ffmpeg image' => ['<?php $image = "ghcr.io/baander-app/ffmpeg-baander-static:latest";', 'default-image'];
        yield 'ffmpeg image by digest' => ['<?php $image = "ghcr.io/baander-app/ffmpeg-baander-static@sha256:' . str_repeat('a', 64) . '";', 'default-image'];
        yield 'concatenated image' => ['<?php $image = "martinjuul/" . "baander-app:latest";', 'default-image'];
        yield 'manual helper' => ['<?php require __DIR__ . "/helper.php";', 'manual-loader'];
        yield 'manual helper called autoload' => ['<?php $autoload = __DIR__ . "/helper.php"; require $autoload;', 'manual-loader'];
        yield 'obsolete import' => ['<?php use Baander\\DevEnvironment\\Docker;', 'obsolete-helper'];
        yield 'obsolete grouped import' => ['<?php use Baander\\DevEnvironment\\{Runner, Docker};', 'obsolete-helper'];
        yield 'obsolete source path' => ['<?php $path = "/DevEnvironment/Runner.php";', 'obsolete-helper'];
        yield 'generated process' => ["<?php \$probe = <<<'PHP_CODE'\nproc_open(\$argv, [], \$pipes);\nPHP_CODE;", 'process-engine'];
        yield 'generated root' => ["<?php \$probe = <<<'PHP_CODE'\nrequire '/var/www/html/vendor/autoload.php';\nPHP_CODE;", 'application-root'];
        yield 'generated docker' => ["<?php \$probe = <<<'PHP_CODE'\n<?php \$argv = ['docker', 'ps'];\nPHP_CODE;", 'raw-docker'];
        yield 'generated shell docker' => ["<?php \$probe = <<<'SHELL'\ndocker run --rm \$image\nSHELL;", 'raw-docker'];
    }

    #[DataProvider('forbiddenSources')]
    public function testRejectsPolicyBypasses(string $source, string $rule): void
    {
        $violations = SourcePolicy::violations('packages/baander-dev-qualification/src/Fixtures/NewWorkflow.php', $source);
        self::assertContains($rule, array_column($violations, 'rule'));
        foreach ($violations as $violation) {
            self::assertSame('packages/baander-dev-qualification/src/Fixtures/NewWorkflow.php', $violation['path']);
            self::assertGreaterThan(0, $violation['line']);
        }
    }

    public function testAllowsMethodsCommentsAndResolvedRuntimeValues(): void
    {
        $source = <<<'PHP_CODE'
            <?php
            // proc_open($argv); docker and /var/www/html are discussed here.
            $db->exec('CREATE TABLE example (id int)');
            $docker->exec($container, $arguments);
            Example::system();
            function exec() {}
            $executor->run([$dockerExecutable, 'ps']);
            $image = $configuration->images->application;
            $dsn = 'redis://default:test-only@redis:6379';
            $role = $state['docker'];
            Runtime::require($ready, 'A contract is required');
            foreach (['docker', 'tar'] as $binary) {}
            PHP_CODE;
        self::assertSame([], SourcePolicy::violations('packages/baander-dev-qualification/src/Fixtures/NewWorkflow.php', $source));
    }

    public function testTheProjectsLoadersRemainSupported(): void
    {
        self::assertSame([], SourcePolicy::violations('scripts/new-entrypoint.php', '<?php require __DIR__ . "/vendor/autoload.php";'));
        self::assertSame([], SourcePolicy::violations('scripts/bootstrap.php', '<?php $autoload = __DIR__ . "/vendor/autoload.php"; require $autoload;'));
        $controller = '<?php require $source . "/packages/baander-dev-environment/resources/controller-autoload.php";';
        foreach (['scripts/dev-environment.php', 'packages/baander-dev-environment/tests/Fixtures/new-caller.php'] as $path) {
            self::assertSame([], SourcePolicy::violations($path, $controller));
        }
        self::assertSame(['manual-loader'], array_column(SourcePolicy::violations('scripts/new-entrypoint.php', $controller), 'rule'));
    }

    public function testGeneratedComposerAndLauncherExceptionsRemainCallsiteBound(): void
    {
        foreach ([
            'packages/baander-dev-qualification/tests/HttpFixtureTest.php',
            'packages/baander-dev-ci/tests/Backend/StaticCheckStagingStatusTest.php',
            'tests/Support/Tooling/Fixtures/controller-publication-gate.php',
        ] as $path) {
            $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $path);
            self::assertSame([], SourcePolicy::violations($path, $source));
            $extra = "\nrequire \$unapprovedHelper;";
            self::assertContains('manual-loader', array_column(SourcePolicy::violations($path, $source . $extra), 'rule'));
            $includeSource = str_replace('require ', 'include ', $source);
            self::assertContains('stale-exception', array_column(SourcePolicy::violations($path, $includeSource), 'rule'));
            if (str_ends_with($path, 'Test.php')) {
                $helperSource = str_replace('/vendor/autoload.php', '/helper.php', $source);
                self::assertContains('stale-exception', array_column(SourcePolicy::violations($path, $helperSource), 'rule'));
            }
        }
    }

    public function testKnownDefaultAssertionsDoNotAuthorizeNewRuntimeDefaults(): void
    {
        $path = 'packages/baander-configuration/tests/ApplicationLayoutTest.php';
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $path);
        self::assertSame([], SourcePolicy::violations($path, $source));
        $extra = <<<'PHP_CODE'
            <?php $root = '/var/www/html/new-default'; $image = 'martinjuul/baander-app:latest';
            PHP_CODE;
        $rules = array_column(SourcePolicy::violations($path, $source . substr($extra, 5)), 'rule');
        self::assertContains('application-root', $rules);
        self::assertContains('default-image', $rules);
    }

    public function testEngineExceptionDoesNotPermitASecondCallInTheSameFile(): void
    {
        $path = 'packages/baander-process/src/Execution/RunningProcess.php';
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $path);
        self::assertSame([], SourcePolicy::violations($path, $source));
        self::assertContains('process-engine', array_column(SourcePolicy::violations($path, $source . "\nproc_open(\$argv, [], \$pipes);"), 'rule'));
    }

    public function testExceptionBecomesStaleWhenItsCallIsRemovedOrMoved(): void
    {
        $path = 'packages/baander-process/src/Execution/RunningProcess.php';
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . $path);
        $movedSource = str_replace('proc_open(', 'approvedExecutor(', $source);
        self::assertContains('stale-exception', array_column(SourcePolicy::violations($path, $movedSource), 'rule'));
        self::assertContains('process-engine', array_column(SourcePolicy::violations('packages/baander-process/src/Execution/NewEngine.php', $source), 'rule'));
    }

    /** @return iterable<string,array{string}> */
    public static function packageSourceDirectories(): iterable
    {
        foreach ([
            'core', 'filesystem', 'process', 'configuration', 'containers', 'images', 'deployment',
            'dev-environment', 'dev-qualification', 'dev-dependencies',
            'dev-website', 'dev-ci', 'dev-registry',
        ] as $package) {
            yield $package => ['packages/baander-' . $package . '/src'];
        }
    }

    #[DataProvider('packageSourceDirectories')]
    public function testNewNestedFilesAreDiscoveredAndVendorAndSymlinksAreIgnored(string $packageSource): void
    {
        $root = sys_get_temp_dir() . '/baander-source-policy-' . bin2hex(random_bytes(8));
        $directory = $root . '/' . $packageSource . '/New';
        mkdir($directory . '/vendor', 0700, true);
        mkdir($root . '/scripts', 0700);
        file_put_contents($root . '/scripts/entrypoint.php', '<?php function compositionProbe() {} class Subject { public function methodOnly() {} }');
        file_put_contents($directory . '/Added.php', <<<'PHP_CODE'
            <?php
            namespace Baander\DevQualification\Fixtures;
            use function compositionProbe as aliasProbe;
            proc_open($argv, [], $pipes);
            compositionProbe();
            \compositionProbe();
            aliasProbe();
            $subject->compositionProbe();
            methodOnly();
            PHP_CODE);
        file_put_contents($directory . '/vendor/Ignored.php', '<?php shell_exec($command);');
        symlink($directory . '/Added.php', $directory . '/Linked.php');
        try {
            $violations = SourcePolicy::check($root);
            self::assertCount(4, $violations);
            self::assertSame($packageSource . '/New/Added.php', $violations[0]['path']);
            self::assertSame('process-engine', $violations[0]['rule']);
            $helperViolations = array_slice($violations, 1);
            self::assertSame(['composition-helper', 'composition-helper', 'composition-helper'], array_column($helperViolations, 'rule'));
        } finally {
            unlink($directory . '/Linked.php');
            unlink($directory . '/Added.php');
            unlink($directory . '/vendor/Ignored.php');
            unlink($root . '/scripts/entrypoint.php');
            rmdir($root . '/scripts');
            rmdir($directory . '/vendor');
            rmdir($directory);
            for ($parent = dirname($directory); $parent !== $root; $parent = dirname($parent)) {
                rmdir($parent);
            }
            rmdir($root);
        }
    }
}
