#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\Configuration\ToolingConfiguration;
use Baander\DevCi\Backend\Coordinator;
use Baander\DevCi\Backend\StackIsolation;
use Baander\DevCi\Suites\Command;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Qualification\DevelopmentQualification;
use Baander\DevQualification\Acceptance\BrowserCheckpoint;
use Baander\DevQualification\Acceptance\DatabaseDrill;
use Baander\DevQualification\Acceptance\HostCheck;
use Baander\DevQualification\Acceptance\XdebugDrill;
use Baander\DevQualification\Fixtures\Database\PoolerOutage;
use Baander\DevQualification\Fixtures\DockerContext;
use Baander\DevQualification\Fixtures\Http\DnsQualification;
use Baander\DevQualification\Fixtures\Http\ProxyQualification;
use Baander\DevQualification\Fixtures\Media\BlurayTitleInput;
use Baander\DevQualification\Fixtures\Messaging\Qualification;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\DevQualification\Fixtures\Startup\Probe;
use Baander\DevQualification\Fixtures\Web\CapacityWorkflow;
use Baander\DevQualification\Fixtures\Web\RuntimeWorkflow;
use Baander\DevQualification\Fixtures\Web\SecurityWorkflow;
use Baander\DevQualification\Fixtures\Web\ShutdownWorkflow;
use Baander\DevQualification\Fixtures\Worker\Autoscaling;
use Baander\DevQualification\Fixtures\Worker\Command as WorkerCommand;
use Baander\DevQualification\Fixtures\Worker\Containment;
use Baander\DevQualification\Fixtures\Worker\ControlCapacity;
use Baander\DevQualification\Fixtures\Worker\LegacyRuntime;
use Baander\DevQualification\Fixtures\Worker\Lifecycle;
use Baander\DevQualification\Fixtures\Worker\MediaControl;
use Baander\DevQualification\Fixtures\Worker\OperatorQualification;
use Baander\DevQualification\Fixtures\Worker\Production;
use Baander\DevQualification\Fixtures\Worker\Recovery;
use Baander\DevQualification\Fixtures\Worker\Retirement;
use Baander\DevRegistry\ContainerQualification;
use Baander\DevRegistry\QualificationRunner;
use Baander\DevRegistry\StaticAnalysis\Pins;
use Baander\DevRegistry\StaticQualification;
use Baander\DevRegistry\StorageValidator;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\SignalScope;
use Baander\Process\Runtime\Requirements;
use Baander\Registry\Inventory\Inventory;
use Baander\Registry\Qualification\BoundedStorage;

require __DIR__ . '/bootstrap.php';

$root = dirname(__DIR__);

// Worker drills: a usage error exits 2, any other failure with its fixture status.
$drill = static fn(Closure $entry): Closure => static function (array $arguments) use ($entry, $root): int {
    try {
        Requirements::check();
        return $entry($arguments, $root);
    } catch (InvalidArgumentException $error) {
        fwrite(STDERR, Runtime::failure($error) . "\n");
        return 2;
    } catch (Throwable $error) {
        fwrite(STDERR, Runtime::failure($error) . "\n");
        return Runtime::status($error);
    }
};

// Web, messaging and startup drills take only the root and exit with their fixture status.
$workflow = static fn(Closure $entry): Closure => static function () use ($entry, $root): int {
    try {
        Requirements::check();
        return $entry($root);
    } catch (Throwable $error) {
        fwrite(STDERR, Runtime::failure($error) . "\n");
        return Runtime::status($error);
    }
};

// Backend coordinator and stack isolation: a usage error exits 2, any other failure 1.
$backend = static fn(Closure $entry): Closure => static function (array $arguments) use ($entry, $root): int {
    try {
        Requirements::check();
        return $entry($arguments, $root);
    } catch (InvalidArgumentException $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        return 2;
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        return 1;
    }
};

// Registry qualifications check their own requirements and exit with a failure's code in 1..255, else 1.
$registry = static fn(Closure $entry): Closure => static function (array $arguments) use ($entry): int {
    try {
        return $entry($arguments);
    } catch (Throwable $failure) {
        fwrite(STDERR, $failure->getMessage() . "\n");
        return $failure->getCode() > 0 && $failure->getCode() <= 255 ? $failure->getCode() : 1;
    }
};

// Development acceptance drills take the root and the environment and exit with a failure's code in 1..255, else 1.
$acceptance = static fn(Closure $entry): Closure => static function () use ($entry, $root): int {
    try {
        Requirements::check();
        $entry($root, getenv());
        return 0;
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        return $error->getCode() > 0 && $error->getCode() <= 255 ? $error->getCode() : 1;
    }
};

/** @var array<string,Closure(list<string>,Command):int> $drivers */
$drivers = [
    'backend' => $backend(Coordinator::main(...)),
    'backend-stack-isolation' => $backend(StackIsolation::main(...)),
    'docker-context' => $drill(DockerContext::main(...)),
    'dev-environment' => static function (array $arguments, Command $command) use ($root): int {
        $executor = null;
        $signals = new SignalScope();
        try {
            Requirements::check();
            $environment = getenv();
            $configuration = ToolingConfiguration::forRepository($root, $environment);
            $executor = new EngineExecutor(ExecutionContext::bounded($configuration->budgets->seconds('backend'), $environment, $root));
            return new DevelopmentQualification(
                $root,
                $environment,
                $configuration,
                $executor,
                database: static fn(array $variables): int => $command->call('dev-database', [], $variables),
                workerSource: static fn(array $variables): int => $command->call('dev-worker-source', [], $variables),
                interrupted: static function () use ($signals): ?int {
                    $signals->dispatch();
                    return $signals->receivedSignal();
                },
            )->run($arguments);
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return $error->getCode() > 0 && $error->getCode() < 256 ? $error->getCode() : 1;
        } finally {
            $executor?->close();
            $signals->close();
        }
    },
    'dev-database' => $acceptance(DatabaseDrill::run(...)),
    'dev-xdebug' => $acceptance(XdebugDrill::run(...)),
    'dev-environment-host' => static fn(): int => HostCheck::main(static fn() => Requirements::check(extensions: ['sockets'])),
    'bluray-title-input' => static fn(array $arguments): int => BlurayTitleInput::main($arguments, getenv(), Requirements::check(...)),
    'two-command-browser' => static fn(array $arguments): int => BrowserCheckpoint::main($arguments, $root, getenv(), Requirements::check(...)),
    'container-startup' => $workflow(Probe::main(...)),
    'worker-runtime' => $drill(LegacyRuntime::main(...)),
    'worker-command' => $drill(WorkerCommand::main(...)),
    'worker-operator' => static function (array $arguments) use ($root): int {
        try {
            Requirements::check();
            return OperatorQualification::main($arguments, $root);
        } catch (InvalidArgumentException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return $error->getCode() ?: 2;
        } catch (Throwable $error) {
            fwrite(STDERR, Runtime::failure($error) . "\n");
            return Runtime::status($error);
        }
    },
    'worker-operator-cleanup' => static function (array $arguments) use ($root): int {
        $executor = null;
        try {
            Requirements::check();
            $executor = new EngineExecutor(new ExecutionContext(getenv()));
            return $executor->run(new ProcessSpec(
                [
                    PHP_BINARY,
                    $root . '/vendor/bin/phpunit',
                    '--configuration',
                    $root . '/phpunit-tooling.xml.dist',
                    $root . '/packages/baander-dev-qualification/tests/WorkerCleanupTest.php',
                    ...$arguments,
                ],
                timeout: null,
                passthrough: true,
                processGroup: true,
            ), new CompletionPolicy(null))->exitCode;
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return $error->getCode() > 0 && $error->getCode() < 256 ? $error->getCode() : 1;
        } finally {
            $executor?->close();
        }
    },
    'worker-lifecycle' => $drill(Lifecycle::main(...)),
    'worker-production' => $drill(Production::main(...)),
    'worker-containment' => $drill(Containment::main(...)),
    'worker-retirement' => $drill(Retirement::main(...)),
    'worker-recovery' => $drill(Recovery::main(...)),
    'worker-control-capacity' => $drill(ControlCapacity::main(...)),
    'worker-media-control' => $drill(MediaControl::main(...)),
    'worker-autoscaling' => $drill(Autoscaling::main(...)),
    'messaging' => $workflow(static fn(string $root): int => Qualification::main($root, 'messaging')),
    'outbox-runtime' => $workflow(static fn(string $root): int => Qualification::main($root, 'outbox')),
    'producer-runtime' => $workflow(static fn(string $root): int => Qualification::main($root, 'producer')),
    'web-runtime' => $workflow(RuntimeWorkflow::main(...)),
    'security-runtime' => $workflow(SecurityWorkflow::main(...)),
    'pooler-outage' => $workflow(PoolerOutage::main(...)),
    'web-shutdown' => $workflow(static function (string $root): int {
        new ShutdownWorkflow($root)->run();
        return 0;
    }),
    'live-capacity' => $workflow(static function (string $root): int {
        $frontend = ProcessEnvironment::executable('corepack')
            ?? throw new RuntimeException('Corepack is required to run the existing frontend browser runner.');
        return CapacityWorkflow::main($root, $frontend);
    }),
    'live-capacity-fixture' => static function (array $arguments) use ($root): int {
        try {
            Requirements::check();
            if (count($arguments) !== 1) {
                throw new InvalidArgumentException('Usage: php scripts/test.php hook live-capacity-fixture MANIFEST');
            }
            return CapacityWorkflow::executeFixture($root, $arguments[0]);
        } catch (Throwable $error) {
            fwrite(STDERR, Runtime::failure($error) . "\n");
            return Runtime::status($error);
        }
    },
    'dns-runtime' => static function () use ($root): int {
        try {
            Requirements::check();
            return DnsQualification::main($root);
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return 1;
        }
    },
    'websocket-proxy-logs' => static function (array $arguments) use ($root): int {
        try {
            Requirements::check();
            return ProxyQualification::main($arguments, $root);
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            return Runtime::status($error);
        }
    },
    'registry' => $registry(static function (array $arguments) use ($root): int {
        require_once $root . '/relay/vendor/autoload.php';
        return new QualificationRunner($root, new class implements StorageValidator {
            public function validate(string $root): void
            {
                BoundedStorage::validateRoot($root);
            }
        })->run($arguments);
    }),
    'registry-container' => $registry(static fn(): int => new ContainerQualification($root)->run(false)),
    'registry-backup' => $registry(static fn(): int => new ContainerQualification($root)->run(true)),
    'registry-static' => static function (array $arguments) use ($root): int {
        require_once $root . '/relay/vendor/autoload.php';
        if (!in_array($arguments, [[], ['--pins-notices-only']], true)) {
            fwrite(STDERR, "Usage: php scripts/test.php run registry-static [--pins-notices-only]\n");
            return 2;
        }
        $signals = null;
        $status = 0;
        try {
            Requirements::check();
            $signals = new SignalScope();
            if (!chdir($root)) {
                throw new RuntimeException('Cannot enter repository root.');
            }
            Pins::check($root);
            $components = Inventory::resolutionData($root . '/relay/third_party/inventory');
            echo Inventory::canonical(['status' => 'passed', 'components' => count($components), 'packages' => 0]);
            if ($arguments === []) {
                StaticQualification::run($root);
            }
        } catch (Throwable $failure) {
            fwrite(STDERR, $failure->getMessage() . "\n");
            $status = $failure->getCode() > 0 && $failure->getCode() <= 255 ? $failure->getCode() : 1;
        } finally {
            if ($signals?->receivedSignal() !== null) {
                $status = 128 + $signals->receivedSignal();
            }
            $signals?->close();
        }
        return $status;
    },
];

exit(new Command($root, $drivers, getenv())->main(array_slice($_SERVER['argv'], 1)));
