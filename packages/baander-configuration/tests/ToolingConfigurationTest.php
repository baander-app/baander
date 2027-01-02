<?php

declare(strict_types=1);

namespace Baander\Configuration\Tests;

use Baander\Configuration\ToolingConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolingConfigurationTest extends TestCase
{
    public function testAmbientDockerContextWinsOverHostAndWorkflowContextWinsOverAmbient(): void
    {
        $ambient = ['DOCKER_HOST' => 'unix:///tmp/baander.app-docker.sock', 'DOCKER_CONTEXT' => 'ambient'];
        $configuration = ToolingConfiguration::resolve(environment: $ambient);
        self::assertSame('ambient', $configuration->docker->context);
        self::assertNull($configuration->docker->host);
        $configuration = ToolingConfiguration::resolve(environment: $ambient + ['BAANDER_TEST_DOCKER_CONTEXT' => 'workflow']);
        self::assertSame('workflow', $configuration->docker->context);
        self::assertNull($configuration->docker->host);
        $configuration = ToolingConfiguration::resolve(environment: $ambient + ['BAANDER_TEST_DOCKER_CONTEXT' => '']);
        self::assertSame('ambient', $configuration->docker->context);
    }
    public function testHigherPrecedenceDockerSelectorReplacesOtherSelector(): void
    {
        $host = ToolingConfiguration::resolve(['docker' => ['host' => 'unix:///tmp/baander.app-docker.sock']], ['DOCKER_CONTEXT' => 'environment'], ['docker' => ['context' => 'local']]);
        self::assertSame('unix:///tmp/baander.app-docker.sock', $host->docker->host);
        self::assertNull($host->docker->context);
        self::assertSame('flags', $host->provenance['docker.context']);
        $context = ToolingConfiguration::resolve(['docker' => ['context' => 'flag']], ['DOCKER_HOST' => 'unix:///tmp/baander.app-docker.sock']);
        self::assertSame('flag', $context->docker->context);
        self::assertNull($context->docker->host);
    }

    public function testSamePrecedenceDockerSelectorsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ToolingConfiguration::resolve(['docker' => ['host' => 'unix:///tmp/docker.sock', 'context' => 'context']]);
    }

    public function testInvalidLowerPrecedenceBudgetCannotBeHiddenByFlag(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ToolingConfiguration::resolve(['budgets' => ['backend' => 10]], local: ['budgets' => ['backend' => -1]]);
    }

    public function testResolvedSettingsHaveNonSecretSerialization(): void
    {
        $configuration = ToolingConfiguration::resolve();
        self::assertSame('docker', $configuration->toArray()['docker']['executable']);
        self::assertSame(300.0, $configuration->toArray()['budgets']['cleanup']);
        self::assertSame('defaults', $configuration->toArray()['provenance']['images.browser.reference']);
        self::assertArrayNotHasKey('libraries', $configuration->toArray());
    }
    public function testLeafPrecedenceAndEmptyOptionalEnvironment(): void
    {
        $local = ['budgets' => ['backend' => 50], 'docker' => ['executable' => '/local/docker']];
        $configuration = ToolingConfiguration::resolve(['budgets' => ['backend' => 70]], ['BAANDER_TEST_TIMEOUT' => '60', 'DOCKER_HOST' => ''], $local);
        self::assertSame(70.0, $configuration->budgets->seconds('backend'));
        self::assertSame('/local/docker', $configuration->docker->executable);
        self::assertNull($configuration->docker->host);
        self::assertSame('flags', $configuration->provenance['budgets.backend']);
        self::assertSame(60.0, ToolingConfiguration::resolve(environment: ['BAANDER_TEST_TIMEOUT' => '60'], local: $local)->budgets->seconds('backend'));
        self::assertSame(50.0, ToolingConfiguration::resolve(local: $local)->budgets->seconds('backend'));
        self::assertSame(3600.0, ToolingConfiguration::resolve()->budgets->seconds('backend'));
    }

    public function testEmptyCheckpointDoesNotCompeteWithSelectedCheckpoint(): void
    {
        $configuration = ToolingConfiguration::resolve(environment: ['BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => '', 'BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling-checkpoint']);
        self::assertNotNull($configuration->checkpoint);
        self::assertSame('autoscaling', $configuration->checkpoint->name);
        self::assertSame('worker-autoscaling-checkpoint', $configuration->checkpoint->path);
    }

    public function testACheckpointStartsItsHookThroughTheSuiteCommand(): void
    {
        $control = ToolingConfiguration::resolve(environment: ['BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => 'worker-control-capacity-checkpoint'])->checkpoint;
        $autoscaling = ToolingConfiguration::resolve(local: ['checkpoints' => ['autoscaling' => 'worker-autoscaling-checkpoint']])->checkpoint;
        self::assertSame(
            [PHP_BINARY, '/srv/baander/scripts/test.php', 'hook', 'worker-control-capacity-checkpoint'],
            $control?->argv('/srv/baander'),
        );
        self::assertSame(
            [PHP_BINARY, '-d', 'memory_limit=512M', '/srv/baander/scripts/test.php', 'hook', 'worker-autoscaling-checkpoint'],
            $autoscaling?->argv('/srv/baander'),
        );
    }

    /** @return iterable<string,array{array<string,string>,string}> */
    public static function invalidCheckpoints(): iterable
    {
        yield 'unknown id' => [['BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'nosuch'], 'Checkpoint autoscaling must name a hook in the suite catalog: Unknown test suite entry: nosuch'];
        yield 'script path' => [['BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => '/srv/baander/bin/control-capacity-checkpoint.sh'], 'Checkpoint controlCapacity must name a hook in the suite catalog'];
        yield 'suite id' => [['BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling'], 'Test suite entry worker-autoscaling is a suite, not a hook.'];
        yield 'two checkpoints' => [['BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT' => 'worker-control-capacity-checkpoint', 'BAANDER_TEST_AUTOSCALING_CHECKPOINT' => 'worker-autoscaling-checkpoint'], 'Only one exclusive checkpoint may be selected.'];
    }

    /** @param array<string,string> $environment */
    #[DataProvider('invalidCheckpoints')]
    public function testAnInvalidCheckpointFailsWhenTheConfigurationIsBuilt(array $environment, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ToolingConfiguration::resolve(environment: $environment);
    }

    public function testSavedCheckpointsLoadWithoutAHookLookup(): void
    {
        $snapshot = ToolingConfiguration::resolve()->toArray();
        self::assertNull(ToolingConfiguration::fromArray($snapshot)->checkpoint);
        $snapshot['checkpoint'] = ['name' => 'controlCapacity', 'path' => '/srv/baander/bin/control-capacity-checkpoint.sh'];
        $saved = ToolingConfiguration::fromArray($snapshot)->checkpoint;
        self::assertSame(['controlCapacity', '/srv/baander/bin/control-capacity-checkpoint.sh'], [$saved?->name, $saved?->path]);
    }

    public function testInvalidOverridesAreRejected(): void
    {
        foreach ([['unknown' => true], ['root' => '/opt/app'], ['budgets' => ['backend' => 0]], ['budgets' => ['backend' => INF]], ['budgets' => ['backend' => '60']], ['docker' => ['executable' => '']], ['images' => ['unknown' => ['reference' => 'redis:7']]]] as $local) {
            try {
                ToolingConfiguration::resolve(local: $local);
                self::fail('Accepted invalid override');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testMalformedNonemptyEnvironmentBudgetIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ToolingConfiguration::resolve(environment: ['BAANDER_TEST_TIMEOUT' => 'forever']);
    }

    public function testExplicitEmptyFlagIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ToolingConfiguration::resolve(['docker' => ['host' => '']]);
    }

    public function testSavedInvocationDoesNotAcquireCurrentDefaults(): void
    {
        $snapshot = ToolingConfiguration::resolve([
            'images' => ['application' => ['reference' => 'registry.baander.app/application:saved']],
            'budgets' => ['backend' => 37],
            'checkpoints' => ['controlCapacity' => 'worker-control-capacity-checkpoint'],
        ])->toArray();
        unset($snapshot['images']['mailpit'], $snapshot['budgets']['webRuntime']);
        $saved = json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR) |> ToolingConfiguration::fromArray(...);
        self::assertEquals($snapshot, $saved->toArray());
        self::assertSame(37.0, $saved->budgets->seconds('backend'));
        $this->expectException(\InvalidArgumentException::class);
        $saved->images->role('mailpit');
    }

    /** An update prepares the next release with the settings that another revision's code saved. */
    public function testRenewedSettingsKeepWhatWasChosenAndTakeTheDefaultsOfThisCode(): void
    {
        $saved = ToolingConfiguration::resolve(
            ['budgets' => ['backend' => 37]],
            ['DOCKER_CONTEXT' => 'rancher-desktop', 'BAANDER_BROWSER_IMAGE' => 'registry.baander.app/browser:1', 'BAANDER_BROWSER_PLAYWRIGHT_VERSION' => '1.99.0'],
            ['images' => ['ffmpeg' => ['reference' => 'registry.baander.app/transcoder:own']]],
        )->toArray();
        $expected = $saved;
        // Another revision had other pins, did not know a role yet, and knew settings that are gone.
        $saved['images']['nginx']['reference'] = 'registry.baander.app/frontend:former-pin';
        unset($saved['images']['mailpit'], $saved['provenance']['images.mailpit.reference']);
        $saved['images']['retired'] = ['reference' => 'registry.baander.app/retired:1'];
        $saved['retired'] = ['setting' => 1];
        $saved['provenance'] += ['images.retired.reference' => 'local', 'retired.setting' => 'flags'];

        self::assertEquals($expected, ToolingConfiguration::renew($saved)->toArray());
    }

    public function testSavedBrowserSelectionRequiresItsCompatibilityVersion(): void
    {
        $snapshot = ToolingConfiguration::resolve()->toArray();
        $snapshot['images']['browser']['playwrightVersion'] = null;
        $this->expectException(\InvalidArgumentException::class);
        ToolingConfiguration::fromArray($snapshot);
    }
}
