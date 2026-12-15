<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Infrastructure\Worker\WorkerReadinessObservation;
use Baander\Containers\Docker\Client;
use Baander\Configuration\Suites\SuiteFile;
use Baander\Containers\Docker\Target;
use Baander\DevQualification\Fixtures\Failure;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\DevQualification\Fixtures\Worker\AutoscalingVerifier;
use Baander\DevQualification\Fixtures\Worker\Command;
use Baander\DevQualification\Fixtures\Worker\ControlCapacity;
use Baander\DevQualification\Fixtures\Worker\DrillProfile;
use Baander\DevQualification\Fixtures\Worker\LegacySupervisor;
use Baander\DevQualification\Fixtures\Worker\Measurements;
use Baander\DevQualification\Fixtures\Worker\OperatorScenario;
use Baander\DevQualification\Fixtures\Worker\Production;
use Baander\DevQualification\Fixtures\Worker\Reports;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorkerDrillTest extends TestCase
{
    private const string PROBED_IMAGE = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER_IMAGE = 'sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @return iterable<string,array{list<array{name:string}>|false,list<string>}> */
    public static function registeredConsumerSets(): iterable
    {
        yield 'partial pool' => [[['name' => 'consumer-0']], ['consumer-1']];
        yield 'unrelated pool' => [[['name' => 'foreign']], ['consumer-0', 'consumer-1']];
        yield 'all expected and unrelated' => [[['name' => 'consumer-1'], ['name' => 'foreign'], ['name' => 'consumer-0']], []];
        yield 'unavailable registry' => [false, ['consumer-0', 'consumer-1']];
    }

    /** @param list<array{name:string}>|false $consumers
     * @param list<string> $missing
     */
    #[DataProvider('registeredConsumerSets')]
    public function testFixtureReadinessRequiresEveryConfiguredConsumer(array|false $consumers, array $missing): void
    {
        $runtime = new Runtime(dirname(__DIR__, 3), 5);
        try {
            $result = $runtime->run(
                [PHP_BINARY, 'tests/Fixtures/Worker/worker-command-check.php', 'consumer-readiness',
                    json_encode(['consumer-0', 'consumer-1'], JSON_THROW_ON_ERROR), json_encode($consumers, JSON_THROW_ON_ERROR)],
                env: array_replace($runtime->environment, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0', 'DATABASE_URL' => 'unavailable']),
                check: false,
            );
            self::assertSame($missing === [] ? 0 : 1, $result->exitCode, $result->stderr);
            $evidence = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($missing, $evidence['missing']);
            self::assertSame(['consumer-0', 'consumer-1'], $evidence['expected']);
            self::assertSame($consumers === false ? [] : array_column($consumers, 'name'), $evidence['observed']);
        } finally {
            $runtime->close();
        }
    }

    /** @return iterable<string,array{string,bool}> */
    public static function finalProducerOutcomes(): iterable
    {
        yield 'late final record' => ['complete', true];
        yield 'failed producer' => ['failed', false];
        yield 'truncated final record' => ['truncated', false];
    }

    #[DataProvider('finalProducerOutcomes')]
    public function testFinalEvidenceWaitsForProducerAndRejectsFailedOrTruncatedOutput(string $mode, bool $success): void
    {
        $directory = sys_get_temp_dir() . '/baander-measurements-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $runtime = new Runtime(dirname(__DIR__, 3), 5);
        $docker = new Client(
            $runtime->executor,
            new Target('/usr/bin/docker', 'unix:///fixture.sock', 'fixture-daemon', null, null),
            [],
        );
        $measurements = new Measurements($runtime, $docker, $directory);
        $code = <<<'PHP_CHILD'
            echo "{\"sequence\":0}\n"; fflush(STDOUT);
            while (!is_file(getenv('BAANDER_TEST_SAMPLER_STOP_FILE'))) { usleep(1000); }
            usleep(10000);
            echo $argv[1] === 'truncated' ? '{' : "{\"sequence\":1}\n";
            exit($argv[1] === 'failed' ? 7 : 0);
            PHP_CHILD;
        $measurements->host([PHP_BINARY, '-r', $code, $mode], 'samples.jsonl', 'errors.log', 3);
        try {
            $runtime->await(static function () use ($directory): bool {
                clearstatcache(true, $directory . '/samples.jsonl');
                return is_file($directory . '/samples.jsonl') && filesize($directory . '/samples.jsonl') > 0;
            }, 2, .01);
            try {
                $measurements->finish();
                Reports::publish($directory . '/qualification.json', ['count' => count(Reports::samples($directory . '/samples.jsonl'))]);
                self::assertTrue($success, 'Failed collection published successful evidence');
                self::assertSame(2, Reports::json($directory . '/qualification.json')['count']);
            } catch (RuntimeException $error) {
                if ($success) {
                    throw $error;
                }
                self::assertFileDoesNotExist($directory . '/qualification.json');
            }
        } finally {
            $runtime->close();
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    public function testCleanupFailureRetainsThePrimaryFailureMessage(): void
    {
        $error = new RuntimeException('resource cleanup failed', previous: new RuntimeException('original drill failed'));
        self::assertSame("original drill failed\nresource cleanup failed", Runtime::failure($error));
        self::assertSame(
            143,
            Runtime::status(new RuntimeException('cleanup failed', previous: new Failure('interrupted', 143))),
        );
    }

    public function testRuntimePreservesChildTimeoutAndSignalExitContracts(): void
    {
        $runner = new EngineExecutor(ExecutionContext::bounded(120, getenv(), dirname(__DIR__, 3)));
        foreach (['exit' => 7, 'timeout' => 124, 'term' => 143, 'int' => 130] as $mode => $status) {
            $result = $runner->run(new ProcessSpec([PHP_BINARY, dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/worker-runtime.php', $mode]), new CompletionPolicy(null));
            self::assertSame($status, $result->exitCode, $mode . ': ' . $result->stdout . $result->stderr);
            self::assertNotSame('', $result->stderr);
        }
    }

    public function testMediaReadinessRequiresCurrentBootGenerationAndPid(): void
    {
        $identity = [
            'deploymentId' => 'baander.app:worker-fixture',
            'supervisorBootId' => 'current',
            'workerId' => 'media',
            'generation' => 1,
        ];
        $frame = ['event' => 'worker_media_ready', 'identity' => $identity, 'pid' => 42];
        $logs = "ordinary output\n{malformed\n" . json_encode($frame, JSON_THROW_ON_ERROR) . "\n";
        self::assertTrue(Command::mediaReady('{"media":42}', $logs, 'baander.app:worker-fixture', 'current', 'media'));
        self::assertFalse(Command::mediaReady('{"media":43}', $logs, 'baander.app:worker-fixture', 'current', 'media'));
        self::assertFalse(Command::mediaReady('{"media":42}', $logs, 'baander.app:worker-fixture', 'changed', 'media'));
        self::assertFalse(Command::mediaReady('{malformed', $logs, 'baander.app:worker-fixture', 'current', 'media'));
        self::assertFalse(Command::mediaReady('{}', $logs, 'baander.app:worker-fixture', 'current', 'media'));
        $frame['identity']['generation'] = 2;
        $changedLogs = json_encode($frame, JSON_THROW_ON_ERROR);
        self::assertFalse(Command::mediaReady('{"media":42}', $changedLogs, 'baander.app:worker-fixture', 'current', 'media'));
    }

    public function testCompactMediaReadinessComesFromTheControlLoopsCarrier(): void
    {
        $identity = ['deploymentId' => 'baander.app:worker-fixture', 'supervisorBootId' => 'current', 'workerId' => 'control-loops', 'generation' => 1];
        $logs = json_encode(['event' => 'worker_media_ready', 'pid' => 42, 'identity' => $identity], JSON_THROW_ON_ERROR) . "\n";
        $roles = '{"control-loops":42,"relay":42,"scheduler":42,"media":42}';
        self::assertTrue(Command::mediaReady($roles, $logs, 'baander.app:worker-fixture', 'current', 'control-loops'));
        // Split readiness names the media worker; a carrier that does not hold the media PID proves nothing.
        self::assertFalse(Command::mediaReady($roles, $logs, 'baander.app:worker-fixture', 'current', 'media'));
        self::assertFalse(Command::mediaReady('{"control-loops":43,"media":42}', $logs, 'baander.app:worker-fixture', 'current', 'control-loops'));
        self::assertFalse(Command::mediaReady('{"media":42}', $logs, 'baander.app:worker-fixture', 'current', 'control-loops'));
    }

    /** @return iterable<string,array{string,int,int}> */
    public static function drillLayouts(): iterable
    {
        foreach (['split' => DrillProfile::DEFAULT_PATH, 'compact' => DrillProfile::COMPACT_PATH] as $layout => $path) {
            foreach ([[1, 1], [1, 2], [1, 4], [2, 2]] as [$minimum, $maximum]) {
                yield $layout . ' ' . $minimum . '/' . $maximum => [$path, $minimum, $maximum];
            }
        }
    }

    #[DataProvider('drillLayouts')]
    public function testDrillLayoutFollowsTheApplicationRoleModel(string $path, int $minimum, int $maximum): void
    {
        $drill = DrillProfile::resolve(dirname(__DIR__, 3), [DrillProfile::ENVIRONMENT => $path]);
        $fields = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/autoscaling-profile.json'), true, flags: JSON_THROW_ON_ERROR);
        $profile = WorkerAutoscalingProfile::fromJson(json_encode(['minimumConcurrency' => $minimum, 'maximumConcurrency' => $maximum] + $fields, JSON_THROW_ON_ERROR));
        $deployment = DeploymentProfile::fromJson($drill->json());
        $control = WorkerReadinessObservation::layout('control', $profile, $deployment);
        $execution = WorkerReadinessObservation::layout('execution', $profile, $deployment);

        self::assertSame($deployment->isCompact(), $drill->compact());
        $mediaCarriers = array_filter($control, static fn(array $roles): bool => in_array('media', $roles, true)) |> array_keys(...);
        self::assertSame([$drill->mediaWorker()], $mediaCarriers);
        // The execution supervisor starts the native manager outside its launch attempts.
        self::assertArrayHasKey('native', $execution);
        self::assertSame(['control' => count($control), 'execution' => count($execution) - 1], $drill->launches($minimum, $maximum));
    }

    public function testCompactDrillProfileDiffersFromTheDefaultOnlyInLayoutAndHeap(): void
    {
        $split = DrillProfile::resolve(dirname(__DIR__, 3), [])->value;
        $compact = DrillProfile::resolve(dirname(__DIR__, 3), [DrillProfile::ENVIRONMENT => DrillProfile::COMPACT_PATH])->value;
        self::assertSame(['phpHeapMiB' => 128, 'workerLayout' => 'compact'], array_diff_assoc($compact, $split));
        self::assertSame(['split', 256], [$split['workerLayout'], $split['phpHeapMiB']]);
    }

    public function testTheMovieRecoveryPresetDiffersFromTheDefaultProfileOnlyInItsSingleVideoSlot(): void
    {
        $preset = SuiteFile::load()->entries['movie-recovery-browser'];
        $path = $preset['environment'][DrillProfile::ENVIRONMENT] ?? null;
        self::assertIsString($path);
        $recovery = DrillProfile::resolve(dirname(__DIR__, 3), [DrillProfile::ENVIRONMENT => $path]);
        $default = DrillProfile::resolve(dirname(__DIR__, 3), [])->value;
        self::assertSame(['videoEncoderSlots' => 1], array_diff_assoc($recovery->value, $default));
        self::assertSame([1, 1], [$recovery->videoSlots, $recovery->audioSlots]);
    }

    public function testTheTwoCommandDrillAdmitsOnlyItsBuiltImageAndASupportedEngine(): void
    {
        $image = ['BAANDER_TEST_IMAGE' => 'baander.app/worker:fixture'];
        foreach ([[], ['BAANDER_TEST_BROWSER_ENGINE' => ''], ['BAANDER_TEST_BROWSER_ENGINE' => 'chromium'], ['BAANDER_TEST_BROWSER_ENGINE' => 'firefox']] as $engine) {
            Production::admitTwoCommand([...$image, ...$engine]);
        }
        try {
            Production::admitTwoCommand([...$image, 'BAANDER_TEST_BROWSER_ENGINE' => 'webkit']);
            self::fail('The two-command drill admitted webkit.');
        } catch (Failure $error) {
            self::assertSame([Production::UNSUPPORTED_ENGINE, 'BAANDER_TEST_BROWSER_ENGINE must be chromium or firefox.'], [$error->status, $error->getMessage()]);
            self::assertSame(64, Runtime::status($error));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('BAANDER_TEST_IMAGE: Set the production worker target built from this checkout.');
        Production::admitTwoCommand(['BAANDER_TEST_BROWSER_ENGINE' => 'webkit']);
    }

    public function testFixedAdmissionRequiresAnAcquireTheBrakeExplains(): void
    {
        $profile = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/autoscaling-profile.json'), true, flags: JSON_THROW_ON_ERROR);
        $status = [
            'controllerAgeSeconds' => null,
            'reason' => 'fixed',
            'desired' => 1,
            'evidence' => ['resourceState' => 'known', 'memoryRatio' => 0.31, 'pidsRatio' => 0.002, 'resourceSampleAgeSeconds' => 0.4],
        ];
        self::assertTrue(OperatorScenario::fixedAdmission($status, $profile));
        $stale = ['reason' => 'measurements_unavailable', 'evidence' => ['resourceSampleAgeSeconds' => 3.4] + $status['evidence']] + $status;
        self::assertTrue(OperatorScenario::fixedAdmission($stale, $profile));
        $parked = ['reason' => 'severe_resource_pressure', 'desired' => 0, 'evidence' => ['memoryRatio' => 0.96] + $status['evidence']] + $status;
        self::assertTrue(OperatorScenario::fixedAdmission($parked, $profile));
        $heldParked = ['desired' => 0] + $stale;
        self::assertTrue(OperatorScenario::fixedAdmission($heldParked, $profile));
        foreach ([
            'controller age' => ['controllerAgeSeconds' => 0.5] + $status,
            'no acquire yet' => ['evidence' => []] + $status,
            'parked without pressure' => ['reason' => 'severe_resource_pressure', 'desired' => 0] + $status,
            'stale reason on a fresh sample' => ['reason' => 'measurements_unavailable'] + $status,
            'autoscaler evidence' => ['evidence' => ['queueState' => 'known']] + $status,
        ] as $case => $candidate) {
            self::assertFalse(OperatorScenario::fixedAdmission($candidate, $profile), $case);
        }
        self::assertFalse(OperatorScenario::fixedAdmission($status, ['maximumConcurrency' => 2] + $profile), 'scaling count');
    }

    public function testAMeasurementGapCapsAFixedCountAtOneOrKeepsItParked(): void
    {
        $profile = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/autoscaling-profile.json'), true, flags: JSON_THROW_ON_ERROR);
        $stale = ['resourceState' => 'known', 'memoryRatio' => 0.31, 'pidsRatio' => 0.002, 'resourceSampleAgeSeconds' => 3.4];
        $admitted = static fn(int $target, string $reason, array $evidence): ?string => AutoscalingVerifier::fixedAdmission(
            ['target' => $target, 'reason' => $reason, 'evidence' => $evidence],
            4,
            $profile,
        );

        self::assertSame('fixed', $admitted(4, 'fixed', ['resourceSampleAgeSeconds' => 0.4] + $stale));
        self::assertSame('measurements_unavailable', $admitted(1, 'measurements_unavailable', $stale));
        self::assertSame('measurements_unavailable', $admitted(0, 'measurements_unavailable', $stale));
        self::assertNull($admitted(4, 'measurements_unavailable', $stale));
        self::assertNull($admitted(2, 'measurements_unavailable', $stale));
        self::assertNull($admitted(4, 'fixed', $stale));
    }

    public function testStoppedSummaryAcceptsJsonKeyOrderButRejectsDuplicatesAndWrongCounts(): void
    {
        $valid = '{"exitCode":1,"event":"worker_supervisor_stopped","launchAttempts":4,"cause":{"reason":"stop_requested"}}';
        Command::validateStopped($valid, 1, 4);
        Command::validateStopped('{"cause":null,"exitCode":1,"event":"worker_supervisor_stopped","launchAttempts":4}', 1, 4);
        Command::validateStopped($valid, 1, 4, 'stop_requested');
        $retired = '{"exitCode":0,"event":"worker_supervisor_stopped","launchAttempts":4,"cause":{"reason":"retirement_requested","trigger":{"reason":"role_failed"}}}';
        Command::validateStopped($retired, 0, 4, 'retirement_requested');
        foreach ([[$valid, 1, 'retirement_requested'], ['{"cause":null,"exitCode":1,"event":"worker_supervisor_stopped","launchAttempts":4}', 1, 'stop_requested']] as [$logs, $exit, $reason]) {
            try {
                Command::validateStopped($logs, $exit, 4, $reason);
                self::fail('Accepted a worker stop summary with another cause');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('stop summary', $error->getMessage());
            }
        }
        foreach ([
            '{"exitCode":1,"event":"worker_supervisor_stopped","launchAttempts":4}',
            str_replace('{"reason":"stop_requested"}', '"stop_requested"', $valid),
            $valid . "\n" . $valid,
            str_replace('"launchAttempts":4', '"launchAttempts":5', $valid),
            str_replace('"exitCode":1', '"exitCode":"1"', $valid),
            '{}',
        ] as $logs) {
            try {
                Command::validateStopped($logs, 1, 4);
                self::fail('Accepted wrong worker stop evidence');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('stop summary', $error->getMessage());
            }
        }
    }

    public function testProductionImageContractRejectsWebOrDevelopmentConfiguration(): void
    {
        $config = [
            'User' => 'www-data',
            'Entrypoint' => ['/usr/local/bin/start-worker.sh'],
            'WorkingDir' => '/qualified/application',
            'Cmd' => null,
            'Healthcheck' => ['Test' => ['NONE']],
            'Env' => ['APP_HOME=/qualified/application', 'APP_ENV=prod', 'APP_DEBUG=0'],
            'Volumes' => null,
        ];
        Production::validateConfiguration($config, '/qualified/application');
        foreach ([
            ['User' => 'root'],
            ['Entrypoint' => ['app:serve']],
            ['Entrypoint' => ['/usr/local/bin/php', '/qualified/application/bin/worker-supervisor.php']],
            ['WorkingDir' => '/obsolete/application'],
            ['Env' => ['APP_ENV=prod', 'APP_DEBUG=0']],
            ['Env' => ['APP_HOME=/obsolete/application', 'APP_ENV=prod', 'APP_DEBUG=0']],
            ['Cmd' => ['web']],
            ['Healthcheck' => ['Test' => ['CMD', 'curl']]],
            ['Env' => ['APP_HOME=/qualified/application', 'APP_ENV=test', 'APP_DEBUG=0']],
            ['Env' => ['APP_HOME=/qualified/application', 'APP_ENV=prod', 'APP_DEBUG=1']],
            ['Volumes' => ['/source' => []]],
        ] as $change) {
            // PHPUnit's failure is itself a RuntimeException, so the refusal is recorded, not caught around fail().
            $refusal = null;
            try {
                Production::validateConfiguration(array_replace($config, $change), '/qualified/application');
            } catch (RuntimeException $error) {
                $refusal = $error->getMessage();
            }
            self::assertNotNull($refusal, 'Accepted invalid production worker configuration: ' . json_encode($change));
            self::assertNotSame('', $refusal);
        }
    }

    public function testProductionImageCurlMustCompleteAHybridOnlyHandshakeThatX25519AloneFails(): void
    {
        // The accepted report is the probe's own output in a worker image with OpenSSL 3.5.9 and curl 8.14.1.
        $completed = ['errno' => 0, 'status' => 200, 'error' => ''];
        $handshakeFailure = ['errno' => 35, 'status' => 0, 'error' => 'TLS connect error: error:0A000410:SSL routines::ssl/tls alert handshake failure'];
        $report = static fn(array $default, array $x25519): string => json_encode(['default' => $default, 'x25519' => $x25519], JSON_THROW_ON_ERROR);
        Production::validateOutboundKeyExchange($report($completed, $handshakeFailure));
        foreach ([
            'a default request that offers no hybrid group' => $report($handshakeFailure, $handshakeFailure),
            'a server that also accepts X25519' => $report($completed, $completed),
            'a restricted request that failed before any handshake' => $report($completed, ['errno' => 7, 'status' => 0, 'error' => 'Failed to connect to 127.0.0.1 port 8443']),
            'a default request the server answered with an error' => $report(['errno' => 0, 'status' => 500, 'error' => ''], $handshakeFailure),
            'no output' => '',
        ] as $case => $output) {
            $refusal = null;
            try {
                Production::validateOutboundKeyExchange($output);
            } catch (RuntimeException $error) {
                $refusal = $error->getMessage();
            }
            self::assertNotNull($refusal, 'Accepted an outbound TLS probe report with ' . $case);
            self::assertStringContainsString('X25519MLKEM768', $refusal, $case);
        }
    }

    public function testAProbeReceiptForTheSameImageSkipsTheProductionProbes(): void
    {
        self::withProbeReceipt(static function (string $receipt): void {
            $environment = ['BAANDER_TEST_PRODUCTION_PROBE_RECEIPT' => $receipt];
            $probes = 0;
            $probe = static function () use (&$probes): void {
                ++$probes;
            };
            self::assertTrue(Production::probeOnce($environment, self::PROBED_IMAGE, $probe));
            self::assertSame(self::PROBED_IMAGE . "\n", file_get_contents($receipt));
            self::assertFalse(Production::probeOnce($environment, self::PROBED_IMAGE, $probe));
            self::assertSame(1, $probes);
        });
    }

    public function testAProbeReceiptForAnotherImageIsReplacedByRenameOnceTheProbesPass(): void
    {
        self::withProbeReceipt(static function (string $receipt): void {
            file_put_contents($receipt, self::OTHER_IMAGE . "\n");
            $reader = fopen($receipt, 'rb');
            $probes = 0;
            $probe = static function () use (&$probes): void {
                ++$probes;
            };
            try {
                self::assertTrue(Production::probeOnce(['BAANDER_TEST_PRODUCTION_PROBE_RECEIPT' => $receipt], self::PROBED_IMAGE, $probe));
                self::assertSame(1, $probes);
                self::assertSame(self::PROBED_IMAGE . "\n", file_get_contents($receipt));
                // A write in place would show the new ID through the handle opened before it.
                self::assertSame(self::OTHER_IMAGE . "\n", stream_get_contents($reader));
                $entries = scandir(dirname($receipt));
                self::assertSame(['.', '..', 'receipt'], $entries);
            } finally {
                fclose($reader);
            }
        });
    }

    public function testAFailingProductionProbeWritesNoReceipt(): void
    {
        self::withProbeReceipt(static function (string $receipt): void {
            $environment = ['BAANDER_TEST_PRODUCTION_PROBE_RECEIPT' => $receipt];
            $failing = static function (): void {
                throw new RuntimeException('Disc library gate failed');
            };
            foreach ([null, self::OTHER_IMAGE . "\n"] as $before) {
                if ($before !== null) {
                    file_put_contents($receipt, $before);
                }
                $refusal = null;
                try {
                    Production::probeOnce($environment, self::PROBED_IMAGE, $failing);
                } catch (RuntimeException $error) {
                    $refusal = $error->getMessage();
                }
                self::assertSame('Disc library gate failed', $refusal);
                if ($before === null) {
                    self::assertFileDoesNotExist($receipt);
                } else {
                    self::assertSame($before, file_get_contents($receipt));
                }
            }
        });
    }

    public function testWithoutAProbeReceiptEveryCallRunsTheProductionProbes(): void
    {
        $probes = 0;
        $probe = static function () use (&$probes): void {
            ++$probes;
        };
        self::assertTrue(Production::probeOnce([], self::PROBED_IMAGE, $probe));
        self::assertTrue(Production::probeOnce([], self::PROBED_IMAGE, $probe));
        self::assertSame(2, $probes);
    }

    public function testLegacySupervisorRelocatesEachDeclaredProgramDirectoryAtArgumentBoundaries(): void
    {
        $source = <<<'INI'
            [program:messenger-worker]
            directory=/historical/application
            command=/usr/local/bin/php /historical/application/bin/console messenger:consume async --keep=/historical/application /historical/application-archive/input
            [program:outbox-worker]
            directory=/historical/outbox
            command=/usr/local/bin/php /historical/outbox/bin/console app:outbox:consume
            INI;
        $configuration = parse_ini_string(LegacySupervisor::configuration($source, '/tmp/baander-runtime'), true, INI_SCANNER_RAW);
        self::assertSame('/tmp/baander-runtime', $configuration['program:messenger-worker']['directory']);
        self::assertSame('/tmp/baander-runtime', $configuration['program:outbox-worker']['directory']);
        self::assertSame(
            '/usr/local/bin/php /tmp/baander-runtime/bin/console messenger:consume async --keep=/historical/application /historical/application-archive/input',
            $configuration['program:messenger-worker']['command'],
        );
        self::assertSame('/usr/local/bin/php /tmp/baander-runtime/bin/console app:outbox:consume', $configuration['program:outbox-worker']['command']);
    }

    public function testLegacySupervisorConfigurationPreservesConsumerIdentityAndDisablesHttpAndAutorestart(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/Worker/legacy-supervisord.conf');
        $result = parse_ini_string(LegacySupervisor::configuration($source, '/tmp/baander-runtime'), true, INI_SCANNER_RAW);
        self::assertArrayNotHasKey('program:swoole', $result);
        self::assertSame('false', $result['program:messenger-worker']['autorestart']);
        self::assertSame('/tmp/baander-runtime', $result['program:messenger-worker']['directory']);
        self::assertStringContainsString('/tmp/baander-runtime/bin/console messenger:consume', $result['program:messenger-worker']['command']);
        self::assertSame(
            'MESSENGER_CONSUMER_NAME="%(ENV_HOSTNAME)s-async-%(process_num)02d"',
            $result['program:messenger-worker']['environment'],
        );
        self::assertSame('unix:///tmp/worker-supervisord.sock', $result['supervisorctl']['serverurl']);
        self::assertSame('true', $result['program:outbox-worker']['autorestart']);
    }

    public function testCapacityBaselineRequiresElevenValidSamplesAndControlAuthority(): void
    {
        $directory = sys_get_temp_dir() . '/baander-capacity-baseline-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $runner = new EngineExecutor(ExecutionContext::bounded(120, getenv(), dirname(__DIR__, 3)));
        try {
            $sample = [
                'monotonic' => 1,
                'cpu.stat' => 'usage_usec 0',
                'memory.events' => 'oom_kill 0',
                'pids.events' => 'max 0',
                'heartbeat' => ['bootId' => 'fixture-boot', 'epoch' => 1],
                'lease' => ['owner_boot_id' => 'fixture-boot', 'epoch' => 1],
            ];
            foreach (['control', 'execution'] as $unit) {
                file_put_contents(
                    $directory . '/' . $unit . '-samples.jsonl',
                    str_repeat(json_encode($sample, JSON_THROW_ON_ERROR) . "\n", 11),
                );
            }
            self::assertSame(11, ControlCapacity::baseline($directory)['control']['validBaselineSamples']);
            $sample['lease'] = [];
            file_put_contents(
                $directory . '/control-samples.jsonl',
                str_repeat(json_encode($sample, JSON_THROW_ON_ERROR) . "\n", 12),
            );
            $this->expectExceptionMessage('eleven valid baseline samples');
            ControlCapacity::baseline($directory);
        } finally {
            $runner->run(new ProcessSpec(['rm', '-rf', '--', $directory]));
        }
    }

    public function testRuntimeStreamsObserversWhileWaitingAndRetainsSeparateJsonAndDiagnostics(): void
    {
        $directory = sys_get_temp_dir() . '/baander-worker-stream-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $runtime = new Runtime(dirname(__DIR__, 3), 5);
        try {
            $process = $runtime->start(
                [
                    PHP_BINARY,
                    '-r',
                    'for($i=0;$i<3;++$i){echo json_encode(["sample"=>$i]),"\n";fwrite(STDERR,"diagnostic\n");usleep(30000);}',
                ],
                logPath: $directory . '/samples.jsonl',
                stderrLogPath: $directory . '/errors.log',
            );
            $runtime->pause(.2);
            $result = $runtime->wait($process);
            self::assertSame('', $result->stdout);
            self::assertSame('', $result->stderr);
            self::assertCount(3, file($directory . '/samples.jsonl', FILE_IGNORE_NEW_LINES));
            self::assertSame(str_repeat("diagnostic\n", 3), file_get_contents($directory . '/errors.log'));
            self::assertStringNotContainsString('diagnostic', file_get_contents($directory . '/samples.jsonl'));
        } finally {
            $runtime->cleaning = true;
            $runtime->run(['rm', '-rf', '--', $directory]);
            $runtime->close();
        }
    }

    /** @param callable(string):void $test receives a receipt path inside a private temporary directory */
    private static function withProbeReceipt(callable $test): void
    {
        $directory = sys_get_temp_dir() . '/baander-probe-receipt-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            $test($directory . '/receipt');
        } finally {
            foreach (array_diff(scandir($directory), ['.', '..']) as $name) {
                unlink($directory . '/' . $name);
            }
            rmdir($directory);
        }
    }
}
