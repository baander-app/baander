<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Configuration\Suites\EntryKind;
use Baander\Configuration\Suites\SuiteFile;
use Baander\Configuration\ToolingConfiguration;
use Baander\DevCi\Suites\Budget;
use Baander\DevCi\Suites\SuiteCatalog;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuiteCatalogTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function entry(): array
    {
        return [
            'id' => 'fixture-suite',
            'kind' => 'suite',
            'summary' => 'A fixture suite',
            'driver' => 'fixture',
            'images' => ['application'],
            'budget' => 'backend',
            'requirements' => ['docker'],
            'artifacts' => 'var/test-runs/fixture/',
            'ci' => ['backend-shard'],
        ];
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param list<string> $drivers
     */
    private static function catalog(array $entries, array $drivers = ['fixture']): SuiteCatalog
    {
        $document = ['version' => 1, 'requirements' => ['docker' => 'a Docker daemon'], 'suites' => $entries];
        return SuiteCatalog::fromFile(SuiteFile::fromArray($document), $drivers);
    }

    public function testTheRepositoryCatalogNamesKnownBudgetsImagesAndRequirements(): void
    {
        $file = SuiteFile::load();
        $drivers = array_column($file->entries, 'driver') |> array_unique(...) |> array_values(...);
        $catalog = SuiteCatalog::fromFile($file, $drivers);
        $configuration = ToolingConfiguration::resolve();
        self::assertNotSame([], $catalog->listed());
        foreach ($catalog->listed() as $suite) {
            self::assertNotSame('', $suite->budget->describe($configuration), $suite->id);
        }
        $backend = $catalog->find('backend');
        self::assertNotNull($backend);
        self::assertSame('backend', $backend->budget->name);
        self::assertSame(['BAANDER_TEST_TIMEOUT'], $backend->budget->overrides);
        self::assertSame(['backend-runtime', 'backend-shard'], $backend->ci);
        self::assertSame(['memory_limit' => '512M'], $catalog->find('worker-autoscaling')?->ini);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidEntries(): iterable
    {
        yield 'unknown budget' => [['budget' => 'forever'], 'Test suite fixture-suite: unknown budget forever.'];
        yield 'unknown image role' => [['images' => ['application', 'database']], 'Test suite fixture-suite: unknown image role database.'];
        yield 'unknown driver key' => [['driver' => 'missing'], 'Test suite fixture-suite: unknown driver missing.'];
        yield 'unknown requirement' => [['requirements' => ['kvm']], 'Test suite fixture-suite: unknown host requirement kvm.'];
        yield 'unknown browser engine' => [['browsers' => ['webkit']], 'Test suite fixture-suite: unknown browser engine webkit.'];
        yield 'unknown field' => [['timeout' => 60], 'Test suite fixture-suite: unknown field timeout.'];
        yield 'missing summary' => [['summary' => null], 'Test suite fixture-suite: missing field summary.'];
        yield 'zero seconds' => [['budget' => 0], 'Test suite fixture-suite: budget must name'];
        yield 'override of a fixed budget' => [['budget' => 40, 'budgetOverrides' => ['--timeout']], 'only a named budget has overrides'];
        yield 'malformed override' => [['budgetOverrides' => ['timeout']], 'Test suite fixture-suite: unknown budget override timeout.'];
        yield 'image role twice' => [['images' => ['application', 'application']], 'Test suite fixture-suite: images names application twice.'];
        yield 'hook with suite fields' => [['kind' => 'hook'], 'Test suite fixture-suite: a hook names only its summary, driver and php settings, not images, budget, requirements, artifacts, ci.'];
        yield 'child with a CI job' => [['kind' => 'child', 'images' => null, 'budget' => null, 'requirements' => null, 'artifacts' => null], 'Test suite fixture-suite: a child names only its summary, driver and php settings, not ci.'];
        yield 'hook without a driver' => [['kind' => 'hook', 'driver' => null], 'Test suite fixture-suite: missing field driver.'];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('invalidEntries')]
    public function testAnInvalidEntryFailsWithItsId(array $change, string $message): void
    {
        $entry = array_filter(array_replace(self::entry(), $change), static fn(mixed $value): bool => $value !== null);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::catalog([$entry]);
    }

    public function testTwoEntriesWithOneIdFail(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate test suite id: fixture-suite');
        self::catalog([self::entry(), [...self::entry(), 'summary' => 'The same id again']]);
    }

    public function testAComposedDriverWithoutAnEntryFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Composed drivers without a catalog entry: orphan');
        self::catalog([self::entry()], ['fixture', 'orphan']);
    }

    public function testAnUndescribedRequirementVocabularyFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Host requirement docker needs a description.');
        $document = ['version' => 1, 'requirements' => ['docker' => ''], 'suites' => [self::entry()]];
        SuiteCatalog::fromFile(SuiteFile::fromArray($document), ['fixture']);
    }

    /** @return array<string,mixed> */
    private static function started(string $id, string $kind): array
    {
        return ['id' => $id, 'kind' => $kind, 'summary' => 'A fixture ' . $kind, 'driver' => 'fixture'];
    }

    public function testOnlySuitesAndPresetsAreListed(): void
    {
        $hook = [...self::started('fixture-hook', 'hook'), 'php' => ['memory_limit' => '512M']];
        $child = self::started('fixture-child', 'child');
        $preset = ['id' => 'fixture-preset', 'kind' => 'preset', 'summary' => 'A fixture preset', 'base' => 'fixture-suite'];
        $catalog = self::catalog([$hook, $preset, self::entry(), $child]);
        self::assertSame(['fixture-preset', 'fixture-suite'], array_column($catalog->listed(), 'id'));
        $started = $catalog->find('fixture-hook');
        self::assertNotNull($started);
        self::assertSame(EntryKind::Hook, $started->kind);
        self::assertSame(['memory_limit' => '512M'], $started->ini);
        self::assertSame('fixture', $catalog->find('fixture-child')?->driver);
        self::assertNull($catalog->find('nosuch'));
    }

    public function testAPresetRunsItsBaseDriverAndTakesTheFieldsItDoesNotName(): void
    {
        $catalog = self::catalog([
            [...self::entry(), 'php' => ['memory_limit' => '512M'], 'browsers' => ['chromium']],
            [
                'id' => 'fixture-preset',
                'kind' => 'preset',
                'summary' => 'A fixture preset',
                'base' => 'fixture-suite',
                'php' => ['precision' => '7'],
                'arguments' => ['--testsuite', 'Unit'],
                'defaultArguments' => ['tests/Unit'],
                'environment' => ['BAANDER_TEST_TWO_COMMAND' => '1'],
                'budget' => 'workerCapacity',
            ],
        ]);
        $preset = $catalog->find('fixture-preset');
        self::assertNotNull($preset);
        self::assertSame(EntryKind::Preset, $preset->kind);
        self::assertSame(['fixture-suite', 'fixture'], [$preset->base, $preset->driver]);
        self::assertSame(['application'], $preset->images);
        self::assertSame(['docker'], $preset->requirements);
        self::assertSame(['chromium'], $preset->browsers);
        self::assertSame('var/test-runs/fixture/', $preset->artifacts);
        self::assertSame('workerCapacity', $preset->budget->name);
        self::assertSame([], $preset->ci);
        self::assertSame(['memory_limit' => '512M', 'precision' => '7'], $preset->ini);
        self::assertSame(['BAANDER_TEST_TWO_COMMAND' => '1'], $preset->environment);
        self::assertSame(['--testsuite', 'Unit', 'tests/Unit'], $preset->arguments([]));
        self::assertSame(['--testsuite', 'Unit', '--filter', 'X'], $preset->arguments(['--filter', 'X']));
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidPresets(): iterable
    {
        yield 'unknown base' => [['base' => 'nosuch'], 'Test suite fixture-preset: base nosuch is not a suite or shell drill in the catalog.'];
        yield 'hook as base' => [['base' => 'fixture-hook'], 'Test suite fixture-preset: base fixture-hook is not a suite or shell drill in the catalog.'];
        yield 'preset as base' => [['base' => 'fixture-preset'], 'Test suite fixture-preset: base fixture-preset is not a suite or shell drill in the catalog.'];
        yield 'missing base' => [['base' => null], 'Test suite fixture-preset: missing field base.'];
        yield 'own driver' => [['driver' => 'fixture'], 'Test suite fixture-preset: a preset runs its base suite\'s driver and names none.'];
        yield 'overrides without a budget' => [['budgetOverrides' => ['BAANDER_TEST_TIMEOUT']], 'budgetOverrides needs the budget it overrides.'];
        yield 'lowercase variable' => [['environment' => ['baander_test' => '1']], 'Test suite fixture-preset: invalid environment variable baander_test.'];
        yield 'numeric variable value' => [['environment' => ['BAANDER_TEST_TWO_COMMAND' => 1]], 'invalid environment variable BAANDER_TEST_TWO_COMMAND.'];
        yield 'environment as a list' => [['environment' => ['BAANDER_TEST_TWO_COMMAND=1']], 'environment must map variable names to values.'];
        yield 'arguments as a string' => [['arguments' => '--testsuite Unit'], 'Test suite fixture-preset: arguments must be a list.'];
        yield 'empty default argument' => [['defaultArguments' => ['']], 'defaultArguments must hold non-empty strings.'];
        yield 'own script' => [['script' => 'drill.sh'], 'Test suite fixture-preset: a preset takes script from its base.'];
        yield 'own switches' => [['switches' => ['BAANDER_TEST_VIDEO_SCENARIO' => ['adaptive']]], 'a preset takes switches from its base.'];
    }

    /**
     * A shell drill: no driver, a script below the repository root.
     *
     * @return array<string,mixed>
     */
    private static function shell(): array
    {
        return [
            'id' => 'fixture-drill',
            'kind' => 'shell',
            'summary' => 'A fixture drill',
            'script' => 'packages/baander-dev-ci/tests/Suites/Fixtures/drill.sh',
            'switches' => ['BAANDER_TEST_VIDEO_SCENARIO' => ['adaptive', 'sparse-seek']],
            'budget' => null,
            'artifacts' => null,
            'ci' => ['browser-playback'],
        ];
    }

    public function testAShellDrillIsListedAndAPresetTakesItsScriptAndSwitches(): void
    {
        $catalog = self::catalog([
            self::shell(),
            ['id' => 'fixture-sparse', 'kind' => 'preset', 'summary' => 'A fixture scenario', 'base' => 'fixture-drill',
                'environment' => ['BAANDER_TEST_VIDEO_SCENARIO' => 'sparse-seek']],
        ], []);
        self::assertSame(['fixture-drill', 'fixture-sparse'], array_column($catalog->listed(), 'id'));
        $drill = $catalog->find('fixture-drill');
        $preset = $catalog->find('fixture-sparse');
        self::assertNotNull($drill);
        self::assertNotNull($preset);
        self::assertSame([EntryKind::Shell, null, 'packages/baander-dev-ci/tests/Suites/Fixtures/drill.sh'], [$drill->kind, $drill->driver, $drill->script]);
        self::assertSame(['browser-playback'], $drill->ci);
        self::assertSame([null, $drill->script, $drill->switches], [$preset->driver, $preset->script, $preset->switches]);
        self::assertSame(['BAANDER_TEST_VIDEO_SCENARIO' => 'sparse-seek'], $preset->environment);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidShellDrills(): iterable
    {
        yield 'driver' => [['driver' => 'fixture'], 'Test suite fixture-drill: a shell drill runs its script and names no driver.'];
        yield 'missing script' => [['script' => null], 'Test suite fixture-drill: missing field script.'];
        yield 'absolute script' => [['script' => '/usr/local/bin/drill.sh'], 'script must name a .sh file below the repository root.'];
        yield 'escaping script' => [['script' => 'packages/../../drill.sh'], 'script must name a .sh file below the repository root.'];
        yield 'not a shell script' => [['script' => 'scripts/test.php'], 'script must name a .sh file below the repository root.'];
        yield 'PHP settings' => [['php' => ['memory_limit' => '512M']], 'Test suite fixture-drill: a shell drill takes no PHP settings.'];
        yield 'budget' => [['budget' => 'browser'], 'Test suite fixture-drill: a shell drill bounds its own steps; its budget must be null.'];
        yield 'switches as a list' => [['switches' => ['BAANDER_TEST_VIDEO_SCENARIO']], 'switches must map variable names to their accepted values.'];
        yield 'switch without values' => [['switches' => ['BAANDER_TEST_VIDEO_SCENARIO' => []]], 'switch BAANDER_TEST_VIDEO_SCENARIO must list its accepted values, the default first.'];
        yield 'lowercase switch' => [['switches' => ['scenario' => ['adaptive']]], 'switch scenario must list its accepted values, the default first.'];
        yield 'repeated value' => [['switches' => ['BAANDER_TEST_VIDEO_SCENARIO' => ['adaptive', 'adaptive']]], 'switch BAANDER_TEST_VIDEO_SCENARIO lists a value twice.'];
        yield 'empty value' => [['switches' => ['BAANDER_TEST_VIDEO_SCENARIO' => ['']]], 'switch BAANDER_TEST_VIDEO_SCENARIO must list non-empty values.'];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('invalidShellDrills')]
    public function testAnInvalidShellDrillFailsWithItsId(array $change, string $message): void
    {
        // A null script removes the field; budget and artifacts keep their null values.
        $drill = array_filter(array_replace(self::shell(), $change), static fn(mixed $value, string $field): bool => $field !== 'script' || $value !== null, ARRAY_FILTER_USE_BOTH);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::catalog([$drill], []);
    }

    public function testOnlyAShellDrillNamesAScript(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Test suite fixture-suite: only a shell drill names a script.');
        self::catalog([[...self::entry(), 'script' => 'drill.sh']]);
    }

    public function testAPresetOfAShellDrillTakesNoPhpSettingsOrBudget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Test suite fixture-sparse: a preset of a shell drill names no php, budget.');
        self::catalog([
            self::shell(),
            ['id' => 'fixture-sparse', 'kind' => 'preset', 'summary' => 'A fixture scenario', 'base' => 'fixture-drill',
                'php' => ['memory_limit' => '512M'], 'budget' => 'browser'],
        ], []);
    }

    public function testAPresetValueMustBeOneItsBaseSwitchAccepts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Test suite fixture-sparse: BAANDER_TEST_VIDEO_SCENARIO accepts adaptive, sparse-seek, not sparse-fresh.');
        self::catalog([
            self::shell(),
            ['id' => 'fixture-sparse', 'kind' => 'preset', 'summary' => 'A fixture scenario', 'base' => 'fixture-drill',
                'environment' => ['BAANDER_TEST_VIDEO_SCENARIO' => 'sparse-fresh']],
        ], []);
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('invalidPresets')]
    public function testAnInvalidPresetFailsWithItsId(array $change, string $message): void
    {
        $preset = array_filter(
            array_replace(['id' => 'fixture-preset', 'kind' => 'preset', 'summary' => 'A fixture preset', 'base' => 'fixture-suite'], $change),
            static fn(mixed $value): bool => $value !== null,
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::catalog([self::entry(), self::started('fixture-hook', 'hook'), $preset]);
    }

    public function testOnlyAPresetNamesABaseArgumentsOrEnvironment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Test suite fixture-suite: only a preset names arguments, environment.');
        self::catalog([[...self::entry(), 'arguments' => ['-x'], 'environment' => ['BAANDER_TEST_TWO_COMMAND' => '1']]]);
    }

    public function testBudgetsDescribeTheirResolvedValueAndSource(): void
    {
        $catalog = self::catalog([
            [...self::entry(), 'budgetOverrides' => ['BAANDER_TEST_TIMEOUT', '--timeout']],
            [...self::entry(), 'id' => 'fixed', 'budget' => 40],
            [...self::entry(), 'id' => 'unbounded', 'budget' => null],
        ]);
        $environment = ToolingConfiguration::resolve(environment: ['BAANDER_TEST_TIMEOUT' => '5400']);
        self::assertSame(
            '5400 s (budget backend, from the environment; override with BAANDER_TEST_TIMEOUT or --timeout)',
            self::budget($catalog, 'fixture-suite')->describe($environment),
        );
        $local = ToolingConfiguration::resolve(local: ['budgets' => ['backend' => 4000]]);
        self::assertStringStartsWith('4000 s (budget backend, from dev.local.json;', self::budget($catalog, 'fixture-suite')->describe($local));
        self::assertSame('40 s, fixed by the suite', self::budget($catalog, 'fixed')->describe($local));
        self::assertSame('none; the suite runs unbounded', self::budget($catalog, 'unbounded')->describe($local));
    }

    private static function budget(SuiteCatalog $catalog, string $id): Budget
    {
        $suite = $catalog->find($id);
        self::assertNotNull($suite, $id);
        return $suite->budget;
    }
}
