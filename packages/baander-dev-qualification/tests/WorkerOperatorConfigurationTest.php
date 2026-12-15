<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use App\Shared\Application\DTO\DeploymentUnit;
use App\Shared\Infrastructure\Worker\RegisteredDeploymentStart;
use Baander\Containers\Docker\Target;
use Baander\Configuration\ToolingConfiguration;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\DevQualification\Fixtures\Worker\BrowserHook;
use Baander\DevQualification\Fixtures\Worker\OperatorCommands;
use Baander\DevQualification\Fixtures\Worker\OperatorConfiguration;
use Baander\DevQualification\Fixtures\Worker\OperatorProvisioning;
use Baander\DevQualification\Fixtures\Worker\OperatorTopology;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerOperatorConfigurationTest extends TestCase
{
    /** @return iterable<string,array{array<string,string>,float}> */
    public static function operatorBudgets(): iterable
    {
        yield 'standalone' => [[], 240.0];
        yield 'paired deployment' => [['BAANDER_TEST_TWO_COMMAND' => '1'], 900.0];
        yield 'Redis lifecycle' => [['BAANDER_TEST_WORKER_LIFECYCLE_PHASE' => 'redis'], 1300.0];
        yield 'PostgreSQL lifecycle' => [['BAANDER_TEST_WORKER_LIFECYCLE_PHASE' => 'postgres'], 1300.0];
        yield 'capacity checkpoint' => [['BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => 'worker-control-capacity-checkpoint'], 900.0];
        yield 'autoscaling checkpoint' => [['BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling-checkpoint'], 900.0];
        yield 'media observation' => [['BAANDER_TEST_MEDIA_CONTROL_OBSERVATION' => '1'], 900.0];
    }

    /** @param array<string,string> $environment */
    #[DataProvider('operatorBudgets')]
    public function testOperatorUsesTheSelectedScenarioBudget(array $environment, float $seconds): void
    {
        $started = Runtime::now();
        $commands = new OperatorCommands(dirname(__DIR__, 3), $environment);
        try {
            $deadline = $commands->runtime->executor->context->deadline;
            self::assertGreaterThanOrEqual($started + $seconds, $deadline);
            self::assertLessThanOrEqual(Runtime::now() + $seconds, $deadline);
        } finally {
            $commands->close();
        }
    }

    public function testScenarioBudgetDoesNotExtendTheOwningDeadline(): void
    {
        $runtime = new Runtime(dirname(__DIR__, 3), 10, []);
        try {
            $command = $runtime->executor->context->command(new ProcessSpec(['php', 'operator.php'], timeout: 600));
            self::assertGreaterThan(0, $command->timeout);
            self::assertLessThanOrEqual(10, $command->timeout);
        } finally {
            $runtime->close();
        }
    }

    public function testAutoscalingAggregateHasASeparateBudgetFromEachProfile(): void
    {
        $configuration = ToolingConfiguration::resolve();
        self::assertSame(900.0, $configuration->budgets->seconds('workerCapacity'));
        self::assertSame(2000.0, $configuration->budgets->seconds('workerAutoscaling'));
    }

    public function testMediaObservationBuildsAFixtureByDefault(): void
    {
        $configuration = new OperatorConfiguration(['BAANDER_TEST_MEDIA_CONTROL_OBSERVATION' => '1']);
        self::assertTrue($configuration->mediaObservation);
        self::assertFalse($configuration->useImage);
    }

    public function testMediaCostRaisesTheHostRequirementAndSelectsItsEncoder(): void
    {
        $default = new OperatorConfiguration(['BAANDER_TEST_MEDIA_CONTROL_OBSERVATION' => '1']);
        self::assertFalse($default->mediaCost);
        self::assertSame(4, $default->minimumCpus());
        self::assertSame(13, $default->minimumHostMemoryGiB());
        $cost = new OperatorConfiguration(['BAANDER_TEST_MEDIA_CONTROL_OBSERVATION' => '1', 'BAANDER_TEST_MEDIA_COST' => '1', 'BAANDER_TEST_MEDIA_COST_ENCODER' => 'libx265']);
        self::assertSame(10, $cost->minimumCpus());
        self::assertSame(18, $cost->minimumHostMemoryGiB());
        self::assertSame('libx265', $cost->mediaCostEncoder);
        $twoCommand = new OperatorConfiguration(['BAANDER_TEST_TWO_COMMAND' => '1', 'BAANDER_TEST_AUTOSCALING_MAXIMUM' => '4']);
        self::assertSame(16, $twoCommand->minimumHostMemoryGiB());
    }

    /** @return iterable<string,array{array<string,string>,string}> */
    public static function invalidMediaCost(): iterable
    {
        yield 'without native observation' => [['BAANDER_TEST_MEDIA_COST' => '1'], 'Media cost measurement requires native launch observation'];
        yield 'unknown encoder' => [['BAANDER_TEST_MEDIA_CONTROL_OBSERVATION' => '1', 'BAANDER_TEST_MEDIA_COST' => '1', 'BAANDER_TEST_MEDIA_COST_ENCODER' => 'libsvtav1'],
            'BAANDER_TEST_MEDIA_COST_ENCODER must be libx264 or libx265'];
    }

    /** @param array<string,string> $environment */
    #[DataProvider('invalidMediaCost')]
    public function testMediaCostRejectsAnUnobservableOrUnknownEncoder(array $environment, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new OperatorConfiguration($environment);
    }

    public function testAutoscalingRejectsAnUnmodifiedProductionImage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Autoscaling qualification requires a disposable fixture image');
        new OperatorConfiguration([
            'BAANDER_TEST_USE_IMAGE' => '1',
            'BAANDER_TEST_OPERATOR_IN_CONTAINER' => '1',
            'BAANDER_TEST_CHECKOUT_IN_IMAGE' => '1',
            'BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling-checkpoint',
        ]);
    }

    public function testEmptyCheckpointDoesNotHideTheSelectedAutoscalingCheckpoint(): void
    {
        $configuration = new OperatorConfiguration([
            'BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => '',
            'BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling-checkpoint',
        ]);
        self::assertSame('autoscaling', $configuration->checkpoint->name);
        self::assertSame('worker-autoscaling-checkpoint', $configuration->checkpoint->path);
    }

    public function testTheBrowserCheckpointHookTakesEachPhasesArgumentsAfterItsCommand(): void
    {
        $configuration = new OperatorConfiguration(['BAANDER_TEST_TWO_COMMAND' => '1', 'BAANDER_TEST_TWO_COMMAND_CHECKPOINT' => 'two-command-browser']);
        self::assertNotNull($configuration->browserCheckpoint);
        $hook = new BrowserHook($configuration->browserCheckpoint, '/srv/baander');
        $command = [PHP_BINARY, '/srv/baander/scripts/test.php', 'hook', 'two-command-browser'];
        self::assertSame(
            [...$command, 'attached', '/srv/artifacts', OperatorProvisioning::WEB_ORIGIN, 'baander-worker-operator-1', 'web:9501'],
            $hook->phase('attached', '/srv/artifacts', 'baander-worker-operator-1'),
        );
        self::assertSame([...$command, 'cleanup', '/srv/artifacts', 'http://127.0.0.1:19501'], $hook->cleanup('/srv/artifacts', 'http://127.0.0.1:19501'));
        self::assertNull(new OperatorConfiguration([])->browserCheckpoint);
    }

    /** @return iterable<string,array{string,string}> */
    public static function invalidBrowserCheckpoints(): iterable
    {
        yield 'unknown id' => ['nosuch', 'BAANDER_TEST_TWO_COMMAND_CHECKPOINT must name a hook in the suite catalog: Unknown test suite entry: nosuch'];
        yield 'script path' => ['scripts/test-two-command-browser-checkpoint.sh', 'BAANDER_TEST_TWO_COMMAND_CHECKPOINT must name a hook in the suite catalog'];
        yield 'suite id' => ['movie-endpoint-browser', 'Test suite entry movie-endpoint-browser is a preset, not a hook.'];
    }

    #[DataProvider('invalidBrowserCheckpoints')]
    public function testAnInvalidBrowserCheckpointFailsBeforeAnyContainerStarts(string $id, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new OperatorConfiguration(['BAANDER_TEST_TWO_COMMAND' => '1', 'BAANDER_TEST_TWO_COMMAND_CHECKPOINT' => $id]);
    }

    public function testConflictingCheckpointsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OperatorConfiguration([
            'BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => 'worker-control-capacity-checkpoint',
            'BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling-checkpoint',
        ]);
    }

    public function testContainerTransportRequiresAnExplicitSocketMapping(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OperatorTopology(new Target('/fixture/docker', 'unix:///selected.sock', 'fixture-daemon', null, null), true, []);
    }

    public function testMappedOperatorRetainsTheSelectedDaemonIdentity(): void
    {
        $topology = new OperatorTopology(new Target('/fixture/docker', 'unix:///selected.sock', 'fixture-daemon', null, null), true, [
            'BAANDER_TEST_DOCKER_SOCKET_PATH' => '/daemon/docker.sock',
        ]);
        self::assertSame('/daemon/docker.sock', $topology->operatorTransport->daemonHostSocketPath);
        self::assertSame('unix:///run/baander-tooling/docker.sock', $topology->operatorTarget()->endpoint);
        self::assertSame('fixture-daemon', $topology->operatorTarget()->daemonId);
    }

    public function testWorkerNameIsTheNameTheControllerCreatesTheExecutionContainerUnder(): void
    {
        $boot = str_repeat('a', 32);
        $name = OperatorConfiguration::workerName('operator.baander.app', $boot);
        self::assertSame(RegisteredDeploymentStart::containerName('operator.baander.app', $boot, DeploymentUnit::Execution), $name);
        self::assertMatchesRegularExpression('/\Abaander-worker-[0-9a-f]{32}-a{32}-execution\z/D', $name);
    }
}
