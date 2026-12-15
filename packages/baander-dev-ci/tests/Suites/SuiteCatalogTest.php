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
        yield 'hook with a CI job' => [['kind' => 'hook'], 'Test suite fixture-suite: a hook is never run by a CI job.'];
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

    public function testOnlySuitesAndPresetsAreListed(): void
    {
        $hook = [...self::entry(), 'id' => 'fixture-hook', 'kind' => 'hook', 'ci' => []];
        $child = [...self::entry(), 'id' => 'fixture-child', 'kind' => 'child', 'ci' => []];
        $preset = ['id' => 'fixture-preset', 'kind' => 'preset', 'summary' => 'A fixture preset', 'base' => 'fixture-suite'];
        $catalog = self::catalog([$hook, $preset, self::entry(), $child]);
        self::assertSame(['fixture-preset', 'fixture-suite'], array_column($catalog->listed(), 'id'));
        self::assertSame(EntryKind::Hook, $catalog->find('fixture-hook')?->kind);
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
        yield 'unknown base' => [['base' => 'nosuch'], 'Test suite fixture-preset: base nosuch is not a suite in the catalog.'];
        yield 'hook as base' => [['base' => 'fixture-hook'], 'Test suite fixture-preset: base fixture-hook is not a suite in the catalog.'];
        yield 'preset as base' => [['base' => 'fixture-preset'], 'Test suite fixture-preset: base fixture-preset is not a suite in the catalog.'];
        yield 'missing base' => [['base' => null], 'Test suite fixture-preset: missing field base.'];
        yield 'own driver' => [['driver' => 'fixture'], 'Test suite fixture-preset: a preset runs its base suite\'s driver and names none.'];
        yield 'overrides without a budget' => [['budgetOverrides' => ['BAANDER_TEST_TIMEOUT']], 'budgetOverrides needs the budget it overrides.'];
        yield 'lowercase variable' => [['environment' => ['baander_test' => '1']], 'Test suite fixture-preset: invalid environment variable baander_test.'];
        yield 'numeric variable value' => [['environment' => ['BAANDER_TEST_TWO_COMMAND' => 1]], 'invalid environment variable BAANDER_TEST_TWO_COMMAND.'];
        yield 'environment as a list' => [['environment' => ['BAANDER_TEST_TWO_COMMAND=1']], 'environment must map variable names to values.'];
        yield 'arguments as a string' => [['arguments' => '--testsuite Unit'], 'Test suite fixture-preset: arguments must be a list.'];
        yield 'empty default argument' => [['defaultArguments' => ['']], 'defaultArguments must hold non-empty strings.'];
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
        self::catalog([self::entry(), [...self::entry(), 'id' => 'fixture-hook', 'kind' => 'hook', 'ci' => []], $preset]);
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
