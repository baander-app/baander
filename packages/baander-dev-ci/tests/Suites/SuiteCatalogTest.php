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
        $preset = [...self::entry(), 'id' => 'fixture-preset', 'kind' => 'preset'];
        $catalog = self::catalog([$hook, self::entry(), $child, $preset]);
        self::assertSame(['fixture-suite', 'fixture-preset'], array_column($catalog->listed(), 'id'));
        self::assertSame(EntryKind::Hook, $catalog->find('fixture-hook')?->kind);
        self::assertNull($catalog->find('nosuch'));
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
