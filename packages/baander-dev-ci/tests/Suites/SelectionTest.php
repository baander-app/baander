<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Configuration\Suites\SuiteFile;
use Baander\DevCi\Suites\CheckSelection;
use Baander\DevCi\Suites\PathGlob;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class SelectionTest extends TestCase
{
    private const array BACKEND = ['backend-runtime', 'backend-shard', 'quality-gate'];
    private const array IMAGE = [
        'static-checks', 'tooling-regressions', 'tooling-runner-image', 'development-safety', 'browser-playback',
        'worker-chromium', 'worker-firefox', 'worker-runtime-drills', 'web-runtime-drills',
    ];
    private const array FRONTEND = ['frontend-quality', 'reader-browsers'];
    private const array REGISTRY = [
        'registry-quality', 'registry-static-quality', 'registry-container-quality', 'registry-backup-quality',
        'registry-thread-quality', 'registry-fuzz-quality',
    ];
    /** Workflow jobs that check nothing: publication, daemon cleanup and the selection job itself. */
    private const array NOT_CHECKS = ['build-and-push', 'cleanup', 'select'];

    private static function catalog(): CheckSelection
    {
        return CheckSelection::fromFile(SuiteFile::load());
    }

    /**
     * @param list<string> $changed
     * @return list<string>
     */
    private static function running(array $changed): array
    {
        return array_keys(array_filter(self::catalog()->select($changed)->outputs(), static fn(string $output): bool => $output === 'run'));
    }

    /** @return list<string> */
    private static function every(): array
    {
        return self::catalog()->jobs();
    }

    /**
     * @param list<string> $expected
     * @param list<string> $changed
     */
    private static function assertRunning(array $expected, array $changed): void
    {
        $running = self::running($changed);
        sort($expected);
        sort($running);
        self::assertSame($expected, $running);
    }

    public function testAWebSourceChangeSelectsTheFrontendAndEveryImageConsumerButNotTheBackend(): void
    {
        self::assertRunning([...self::FRONTEND, ...self::IMAGE], ['ui/web/src/features/player/Player.tsx']);
    }

    public function testAWebTestChangeAlsoSelectsTheBackendWhoseSqlConventionTestScansIt(): void
    {
        self::assertRunning([...self::FRONTEND, ...self::IMAGE, ...self::BACKEND], ['ui/web/tests/e2e/movies/movies-fixture.php']);
    }

    public function testARelayChangeSelectsTheRegistryJobsAndTheImageConsumersWhoseBuildContextHoldsRelay(): void
    {
        $running = self::running(['relay/tools/registry_inventory.py']);
        self::assertContains('tooling-regressions', $running);
        foreach (self::REGISTRY as $job) {
            self::assertContains($job, $running);
        }
        self::assertRunning([...self::REGISTRY, ...self::IMAGE, ...self::BACKEND], ['relay/tools/registry_inventory.py']);
    }

    public function testASourceChangeSelectsTheBackendGroupAndEveryImageConsumer(): void
    {
        self::assertRunning([...self::BACKEND, ...self::IMAGE], ['src/Kernel.php']);
    }

    public function testAServerFileTheWebTestsReadAlsoSelectsTheFrontend(): void
    {
        self::assertRunning([...self::BACKEND, ...self::IMAGE, ...self::FRONTEND], ['src/Party/Application/Exception/PartyRefusal.php']);
    }

    public function testAQtClientChangeSelectsOnlyTheClientJobAndTheOneThatItNeeds(): void
    {
        self::assertRunning(['qt-media-prefix', 'qt-client-quality'], ['ui/qt/src/app/main.cpp', 'ui/qt/scripts/check-domain-routes.mjs']);
    }

    public function testTheApiDescriptionAndTheDesignTokensAlsoSelectTheQtClientThatReadsThem(): void
    {
        self::assertContains('qt-client-quality', self::running(['openapi.json']));
        self::assertContains('qt-client-quality', self::running(['ui/design-tokens/build/qml/Theme.qml']));
    }

    public function testTheBookViewAndTheNativeCoresSelectBothNativeClientsThatBuildThem(): void
    {
        foreach (['ui/book-view/dist/host.js', 'packages/baander-client-core/src/library/book_reader.cpp', 'packages/baander-audio-core/CMakeLists.txt'] as $path) {
            self::assertContains('qt-client-quality', self::running([$path]), $path);
            self::assertContains('android-client-quality', self::running([$path]), $path);
        }
    }

    public function testAnAndroidClientChangeSelectsOnlyTheClientJob(): void
    {
        self::assertRunning(['android-client-quality'], ['ui/android/app/build.gradle.kts', 'ui/android/app/src/main/kotlin/app/baander/MainActivity.kt']);
    }

    public function testTheDesignTokensAlsoSelectTheAndroidClientThatReadsThem(): void
    {
        self::assertContains('android-client-quality', self::running(['ui/design-tokens/tokens/base/type.json']));
    }

    /** @return iterable<string,array{string}> */
    public static function sharedInputs(): iterable
    {
        yield 'the root Composer lock' => ['composer.lock'];
        yield 'a nested npm lock' => ['ui/web/yarn.lock'];
        yield 'the selection code' => ['packages/baander-dev-ci/src/Suites/CheckSelection.php'];
        yield 'the catalog' => ['packages/baander-configuration/resources/test-suites.json'];
        yield 'a workflow' => ['.github/workflows/ci.yaml'];
        yield 'a migration' => ['migrations/Version20261214123000.php'];
    }

    #[DataProvider('sharedInputs')]
    public function testASharedInputSelectsEverythingAndNamesIt(string $path): void
    {
        $selection = self::catalog()->select(['src/Kernel.php', $path]);
        self::assertTrue($selection->everything);
        self::assertSame(self::every(), self::running(['src/Kernel.php', $path]));
        self::assertSame('Every check runs: shared input changed: ' . $path . '.', $selection->reason);
    }

    public function testAPathNoRecordClaimsSelectsEverythingAndNamesThePath(): void
    {
        $catalog = self::fixture([
            'checks' => [['summary' => 'Registry', 'jobs' => ['registry-quality'], 'claims' => ['relay/**']], ['summary' => 'Frontend', 'jobs' => ['frontend-quality'], 'claims' => ['ui/**']]],
        ]);
        $selection = $catalog->select(['relay/a.py', 'STRATEGY.md']);
        self::assertTrue($selection->everything);
        self::assertSame(['registry-quality' => 'run', 'frontend-quality' => 'run'], $selection->outputs());
        self::assertSame('Every check runs: no job claims STRATEGY.md.', $selection->reason);
    }

    public function testOnlyIgnoredPathsSelectNothing(): void
    {
        $selection = self::catalog()->select(['.agents/hooks/commit-claims-guard.py', '.agents/hooks/README.md']);
        self::assertSame([], self::running(['.agents/hooks/commit-claims-guard.py']));
        self::assertFalse($selection->everything);
        self::assertStringStartsWith('Only ignored paths changed (.agents/hooks/commit-claims-guard.py', $selection->reason);
    }

    public function testAFileAJobReadsInsideAnIgnoredFolderStaysClaimed(): void
    {
        self::assertNotSame([], self::running(['.agents/skills/prose-fix/scripts/audit_rewrite.php']));
        self::assertSame([], self::running(['.agents/skills/prose-fix/references/jobs.md']));
    }

    public function testADeletedRelayFileSelectsTheRegistryAndARenameIntoSourceSelectsBothOwners(): void
    {
        $deleted = self::running(['relay/tools/old.py']);
        foreach (self::REGISTRY as $job) {
            self::assertContains($job, $deleted);
        }
        self::assertRunning([...self::REGISTRY, ...self::IMAGE, ...self::BACKEND], ['relay/tools/moved.py', 'src/Moved.php']);
        self::assertNotContains('registry-quality', self::running(['src/Moved.php']));
    }

    public function testOneBackendTestFileSelectsTheWholeBackendGroup(): void
    {
        $outputs = self::catalog()->select(['tests/Unit/Library/LibraryTest.php'])->outputs();
        $backend = array_intersect_key($outputs, array_flip(self::BACKEND));
        self::assertSame(['run', 'run', 'run'], array_values($backend));
        self::assertSame('skip', $outputs['frontend-quality']);
    }

    public function testNoUsableBaseSelectsEverythingWithItsReason(): void
    {
        $selection = self::catalog()->select([], 'no green base: the runs API failed');
        self::assertTrue($selection->everything);
        self::assertSame(array_fill_keys(self::every(), 'run'), $selection->outputs());
        self::assertSame('Every check runs: no green base: the runs API failed.', $selection->reason);
    }

    public function testNoChangeSinceTheBaseSelectsNothingAndSaysSo(): void
    {
        $selection = self::catalog()->select([]);
        self::assertSame(array_fill_keys(self::every(), 'skip'), $selection->outputs());
        self::assertSame('No path changed since the base, so no check runs.', $selection->reason);
    }

    public function testTheDescriptionNamesEachRecordsDecisionAndThePathsBehindIt(): void
    {
        $lines = self::catalog()->select(['relay/a.py', 'relay/b.py', 'relay/c.py', 'relay/d.py'])->describe();
        self::assertSame('4 changed paths select the jobs that claim them.', $lines[0]);
        self::assertContains(
            '  registry-quality, registry-static-quality, registry-container-quality, registry-backup-quality, registry-thread-quality, registry-fuzz-quality: run, changed relay/a.py, relay/b.py, relay/c.py and 1 more (the registry and its qualification, built from relay)',
            $lines,
        );
        self::assertContains('  frontend-quality, reader-browsers: skip (the web, shared, book view and token checks, with the repository files their tests read)', $lines);
    }

    public function testTheIgnoreListEqualsTheWorkflowsPathsIgnore(): void
    {
        $workflow = self::workflow();
        self::assertSame($workflow['on']['push']['paths-ignore'], self::catalog()->ignored());
    }

    public function testEveryWorkflowCheckJobIsSelectableOrAlwaysRunsAndNothingElseIsListed(): void
    {
        $workflowJobs = array_keys(self::workflow()['jobs']);
        $jobs = array_values(array_diff($workflowJobs, self::NOT_CHECKS));
        $listed = [...self::catalog()->always, ...self::every()];
        sort($jobs);
        sort($listed);
        self::assertSame($jobs, $listed);
    }

    public function testEveryJobThatStartsTheCiImageClaimsEveryPath(): void
    {
        $workflow = self::workflow();
        foreach (self::catalog()->records as $record) {
            foreach ($record->jobs as $job) {
                if (in_array('build', (array) ($workflow['jobs'][$job]['needs'] ?? []), true)) {
                    $claims = array_map(static fn(PathGlob $glob): string => $glob->pattern, $record->claims);
                    self::assertSame(['**'], $claims, $job . ' starts the CI image, so it claims its whole build context.');
                }
            }
        }
    }

    /** @return iterable<string,array{string,list<string>,list<string>}> */
    public static function globs(): iterable
    {
        yield 'a double star matches nested and root paths' => ['**/composer.json', ['composer.json', 'packages/a/composer.json'], ['composer.json.bak', 'scripts/composer.jsonx']];
        yield 'a folder glob matches every depth below' => ['docs/**', ['docs/a.md', 'docs/plans/b/c.md'], ['docs', 'docs-book/a.md']];
        yield 'a single star stays inside one segment' => ['scripts/build-*', ['scripts/build-website.php', 'scripts/build-wasm.ts'], ['scripts/build-website/x.php']];
        yield 'a literal path matches only itself' => ['openapi.json', ['openapi.json'], ['ui/openapi.json', 'openapi.jsonx']];
        yield 'regular expression characters stay literal' => ['a.b(c)$', ['a.b(c)$'], ['axb(c)$', 'a.bc', 'a.b(c)']];
    }

    /**
     * @param list<string> $matching
     * @param list<string> $other
     */
    #[DataProvider('globs')]
    public function testPathGlobsFollowTheWorkflowFilterSyntax(string $pattern, array $matching, array $other): void
    {
        $glob = new PathGlob($pattern);
        foreach ($matching as $path) {
            self::assertTrue($glob->matches($path), $pattern . ' matches ' . $path);
        }
        foreach ($other as $path) {
            self::assertFalse($glob->matches($path), $pattern . ' does not match ' . $path);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function refusedGlobs(): iterable
    {
        yield 'empty' => [''];
        yield 'a question mark' => ['src/?.php'];
        yield 'a plus sign' => ['src/a+.php'];
        yield 'a character class' => ['src/[ab].php'];
        yield 'a negation' => ['!docs/**'];
        yield 'a leading slash' => ['/src/**'];
        yield 'a parent segment' => ['src/../config/**'];
        yield 'a triple star' => ['src/***'];
        yield 'a space' => ['docs/a b.md'];
    }

    #[DataProvider('refusedGlobs')]
    public function testPathGlobsRefuseSyntaxTheSelectionDoesNotSupport(string $pattern): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PathGlob($pattern);
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function invalidSelections(): iterable
    {
        $record = ['summary' => 'Registry', 'jobs' => ['registry-quality'], 'claims' => ['relay/**']];
        yield 'a job in two records' => [['checks' => [$record, $record]], 'Selection names job registry-quality twice.'];
        yield 'an always job that is also selectable' => [['always' => ['registry-quality'], 'checks' => [$record]], 'Selection names job registry-quality twice.'];
        yield 'a record without claims' => [['checks' => [[...$record, 'claims' => []]]], 'Selection check 1 needs jobs and claims.'];
        yield 'a record without a summary' => [['checks' => [[...$record, 'summary' => ' ']]], 'Selection check 1 needs a summary.'];
        yield 'an unknown record key' => [['checks' => [[...$record, 'suites' => []]]], 'Unknown key in selection check 1.'];
        yield 'an invalid job name' => [['checks' => [[...$record, 'jobs' => ['Registry Quality']]]], 'invalid job name Registry Quality'];
        yield 'an invalid glob' => [['shared' => ['src/?.php']], 'Invalid path pattern: src/?.php'];
    }

    /** @param array<string,mixed> $selection */
    #[DataProvider('invalidSelections')]
    public function testAnInvalidSelectionIsRefused(array $selection, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::fixture($selection);
    }

    public function testASuiteNamingAJobTheSelectionDoesNotListIsRefused(): void
    {
        $this->expectExceptionMessage('Test suite fixture names CI job backend-shard, which the selection does not list.');
        self::fixture([], [['id' => 'fixture', 'kind' => 'suite', 'ci' => ['backend-shard']]]);
    }

    public function testACatalogWithoutASelectionIsRefused(): void
    {
        $this->expectExceptionMessage('The test suite catalog needs a selection object.');
        CheckSelection::fromFile(SuiteFile::fromArray(['version' => 1, 'suites' => []]));
    }

    /**
     * @param array<string,mixed> $selection
     * @param list<array<string,mixed>> $suites
     */
    private static function fixture(array $selection, array $suites = []): CheckSelection
    {
        return CheckSelection::fromFile(SuiteFile::fromArray([
            'version' => 1,
            'suites' => $suites,
            'selection' => [
                'always' => ['build'],
                'shared' => ['composer.lock'],
                'ignored' => ['docs/**'],
                'checks' => [['summary' => 'Registry', 'jobs' => ['registry-quality'], 'claims' => ['relay/**']]],
                ...$selection,
            ],
        ]));
    }

    /** @return array<string,mixed> */
    private static function workflow(): array
    {
        $workflow = Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/ci.yaml');
        self::assertIsArray($workflow);
        /** @var array<string,mixed> $workflow */
        return $workflow;
    }
}
