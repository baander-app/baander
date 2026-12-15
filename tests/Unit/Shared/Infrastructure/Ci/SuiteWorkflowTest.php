<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Ci;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Ties the workflows to the suite catalog. A workflow starts a suite only as
 * `php scripts/test.php run <id>`, and every such id names a suite, preset or shell drill of the
 * catalog. In ci.yaml the tie goes both ways: a job runs a suite only when the suite's catalog
 * entry names that job, and runs every suite whose entry names it. The other workflows have jobs
 * of their own names, which the catalog does not record.
 */
final class SuiteWorkflowTest extends TestCase
{
    private const string CATALOG = 'packages/baander-configuration/resources/test-suites.json';
    private const string CI = 'ci.yaml';
    private const string RUN = '~\bphp scripts/test\.php run ([a-z][a-z0-9-]*)~';
    private const array RUNNABLE = ['suite', 'preset', 'shell'];

    public function testWorkflowsRunTheCatalogSuitesOfTheirJobs(): void
    {
        self::assertSame([], self::violations(self::workflows(), self::catalog()));
    }

    /** @param callable(array<string,array<mixed>>, array<mixed>): array{array<string,array<mixed>>, array<mixed>} $mutate */
    #[DataProvider('mismatchProvider')]
    public function testAMismatchBetweenAWorkflowAndTheCatalogIsReported(callable $mutate, string $expected): void
    {
        [$workflows, $catalog] = $mutate(self::workflows(), self::catalog());

        self::assertContains($expected, self::violations($workflows, $catalog));
    }

    /** @return iterable<string, array{callable, string}> */
    public static function mismatchProvider(): iterable
    {
        $step = static fn(string $file, string $job, string $run): callable => static function (array $workflows, array $catalog) use ($file, $job, $run): array {
            $workflows[$file]['jobs'][$job]['steps'][] = ['name' => 'Injected', 'run' => $run];
            return [$workflows, $catalog];
        };
        yield 'suite missing from the catalog' => [
            $step(self::CI, 'build', 'php scripts/test.php run no-such-suite'),
            'ci.yaml build, Injected: runs no-such-suite, which is no suite, preset or shell drill of the catalog',
        ];
        yield 'hook started as a suite' => [
            $step('dsp-analysis.yaml', 'qualify', 'php scripts/test.php run two-command-browser'),
            'dsp-analysis.yaml qualify, Injected: runs two-command-browser, which is no suite, preset or shell drill of the catalog',
        ];
        yield 'suite run by a job its entry does not name' => [
            $step(self::CI, 'build', 'BAANDER_TEST_IMAGE="$CI_IMAGE" php scripts/test.php run dev-xdebug'),
            'ci.yaml build, Injected: runs dev-xdebug, whose catalog entry does not name build',
        ];
        yield 'suite its CI job never runs' => [
            static function (array $workflows, array $catalog): array {
                foreach ($catalog['suites'] as $index => $entry) {
                    if ($entry['id'] === 'messaging') {
                        $catalog['suites'][$index]['ci'] = ['web-runtime-drills'];
                    }
                }
                return [$workflows, $catalog];
            },
            'ci.yaml web-runtime-drills never runs messaging, which its catalog entry names',
        ];
        yield 'suite started by its old path' => [
            $step(self::CI, 'build', 'bash scripts/test-docker-context.sh'),
            'ci.yaml build, Injected: starts a suite by a scripts/test-* path instead of php scripts/test.php run',
        ];
    }

    /**
     * @param array<string,array<mixed>> $workflows parsed workflows by file name
     * @param array<mixed> $catalog the parsed suite catalog
     * @return list<string>
     */
    private static function violations(array $workflows, array $catalog): array
    {
        $entries = array_column($catalog['suites'], null, 'id');
        $violations = [];
        $ran = [];
        foreach ($workflows as $file => $workflow) {
            foreach ($workflow['jobs'] ?? [] as $job => $definition) {
                foreach ($definition['steps'] ?? [] as $step) {
                    $run = (string) ($step['run'] ?? '');
                    $where = $file . ' ' . $job . ', ' . ($step['name'] ?? 'unnamed step') . ': ';
                    if (str_contains($run, 'scripts/test-')) {
                        $violations[] = $where . 'starts a suite by a scripts/test-* path instead of php scripts/test.php run';
                    }
                    preg_match_all(self::RUN, $run, $matches);
                    foreach ($matches[1] as $id) {
                        $entry = $entries[$id] ?? null;
                        if (!in_array($entry['kind'] ?? null, self::RUNNABLE, true)) {
                            $violations[] = $where . 'runs ' . $id . ', which is no suite, preset or shell drill of the catalog';
                        } elseif ($file === self::CI) {
                            $ran[$id][$job] = true;
                            if (!in_array($job, $entry['ci'] ?? [], true)) {
                                $violations[] = $where . 'runs ' . $id . ', whose catalog entry does not name ' . $job;
                            }
                        }
                    }
                }
            }
        }
        foreach ($entries as $id => $entry) {
            foreach ($entry['ci'] ?? [] as $job) {
                if (!isset($ran[$id][$job])) {
                    $violations[] = 'ci.yaml ' . $job . ' never runs ' . $id . ', which its catalog entry names';
                }
            }
        }
        return $violations;
    }

    /** @return array<string,array<mixed>> */
    private static function workflows(): array
    {
        $workflows = [];
        $directory = self::root() . '/.github/workflows/';
        foreach ([...(glob($directory . '*.yaml') ?: []), ...(glob($directory . '*.yml') ?: [])] as $path) {
            $workflows[basename($path)] = Yaml::parseFile($path);
        }
        return $workflows;
    }

    /** @return array<mixed> */
    private static function catalog(): array
    {
        return json_decode((string) file_get_contents(self::root() . '/' . self::CATALOG), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 5);
    }
}
