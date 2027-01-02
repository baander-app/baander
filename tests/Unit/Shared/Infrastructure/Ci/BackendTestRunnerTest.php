<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Ci;

use App\Tests\Fixtures\BackendRunner\CrashFixtureTest;
use Baander\DevCi\Backend\LockOrders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Driver\Granularity;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Serialization\FileCouldNotBeReadException;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 5) . '/scripts/backend-test-runner.php';

final class BackendTestRunnerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-backend-runner-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function mismatches(): iterable
    {
        yield 'missing' => [['A::test#label'], []];
        yield 'duplicate' => [['A::test#label'], ['A::test#label', 'A::test#label']];
        yield 'unexpected' => [['A::test#label'], ['A::test#different']];
        yield 'empty' => [[], []];
    }

    /** @param list<string> $expected
     * @param list<string> $observed
     */
    #[DataProvider('mismatches')]
    public function testIncompleteIdentitySetsFail(array $expected, array $observed): void
    {
        $this->expectException(\RuntimeException::class);
        \BackendTestRunner::equalIdentities($expected, $observed);
    }

    public function testJunitPreservesDatasetLabels(): void
    {
        $path = $this->directory . '/report.xml';
        file_put_contents($path, '<testsuite><testcase classname="A" name="test with data set &quot;alpha # &quot;quoted&quot;&quot;"/><testcase classname="A" name="test with data set #0"/></testsuite>');
        self::assertSame(['A::test#alpha # "quoted"', 'A::test#0'], \BackendTestRunner::observed($path));
    }

    public function testFilteredDatasetRunsAndFinalizes(): void
    {
        $fixture = dirname(__DIR__, 5) . '/tests/Fixtures/BackendRunner/DatasetFixtureTest.php';
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit failOnRisky="true" failOnWarning="true"><testsuites><testsuite name="Fixtures"><file>' . $fixture . '</file></testsuite></testsuites></phpunit>');
        $this->runHelper(['discover', $this->directory, '-c', $configuration, '--filter=beta', '--fail-on-skipped']);
        $discovery = \BackendTestRunner::readJson($this->directory . '/discovery.json');
        self::assertCount(1, $discovery['files'][$fixture]);
        self::assertStringEndsWith('#beta', $discovery['files'][$fixture][0]);
        self::assertContains('--fail-on-skipped', $discovery['arguments']);
        self::assertFalse($discovery['complete'], 'Only a run of the whole suite can say that nobody needs an accepted lock order.');
        \BackendTestRunner::writeJson($this->directory . '/ordinary.json', ['files' => [$fixture], 'processes' => 1, 'batch' => 1]);
        $this->runHelper(['run', $this->directory, 'ordinary']);
        self::assertSame(['junit' => hash_file('xxh3', $this->directory . '/ordinary.junit.xml')], \BackendTestRunner::readJson($this->directory . '/ordinary.result.json')['hashes']);
        $this->runHelper(['finalize', $this->directory]);
        self::assertSame(1, \BackendTestRunner::readJson($this->directory . '/finalize.json')['count']);
        $started = file((glob($this->directory . '/ordinary.started/*.log') ?: [])[0], FILE_IGNORE_NEW_LINES) ?: [];
        self::assertStringEndsWith('#beta', $started[0]);
        self::assertStringEndsWith(' finished', $started[count($started) - 1]);
    }

    public function testSkippedIdentityIsRecordedWhileStrictFailureIsRetained(): void
    {
        $fixture = dirname(__DIR__, 5) . '/tests/Fixtures/BackendRunner/SkippedFixtureTest.php';
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit><testsuites><testsuite name="Fixtures"><file>' . $fixture . '</file></testsuite></testsuites></phpunit>');
        $this->runHelper(['discover', $this->directory, '-c', $configuration, '--fail-on-skipped']);
        \BackendTestRunner::writeJson($this->directory . '/ordinary.json', ['files' => [$fixture], 'processes' => 1, 'batch' => 1]);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/scripts/backend-test-runner.php', 'run', $this->directory, 'ordinary']);
        $process->run();
        self::assertNotSame(0, $process->getExitCode());
        $result = \BackendTestRunner::readJson($this->directory . '/ordinary.result.json');
        self::assertNotSame(0, $result['status']);
        self::assertSame(1, $result['count']);
    }

    public function testQuotedDatasetLabelsSurviveExecution(): void
    {
        $fixture = dirname(__DIR__, 5) . '/tests/Fixtures/BackendRunner/DatasetFixtureTest.php';
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit executionOrder="random" resolveDependencies="true"><testsuites><testsuite name="Fixtures"><file>' . $fixture . '</file></testsuite></testsuites></phpunit>');
        $this->runHelper(['discover', $this->directory, '-c', $configuration, '--random-seed=12345']);
        $discovery = \BackendTestRunner::readJson($this->directory . '/discovery.json');
        self::assertSame(12345, $discovery['seed']);
        self::assertContains('--order-by=random', $discovery['arguments']);
        self::assertContains('App\\Tests\\Fixtures\\BackendRunner\\DatasetFixtureTest::testLabels#alpha # "quoted"', $discovery['files'][$fixture]);
        \BackendTestRunner::writeJson($this->directory . '/ordinary.json', ['files' => [$fixture], 'processes' => 2, 'batch' => 1]);
        $this->runHelper(['run', $this->directory, 'ordinary']);
        $this->runHelper(['finalize', $this->directory]);
        self::assertSame(2, \BackendTestRunner::readJson($this->directory . '/finalize.json')['count']);
    }

    public function testDefaultRandomSeedIsPinnedDuringDiscovery(): void
    {
        $fixture = dirname(__DIR__, 5) . '/tests/Fixtures/BackendRunner/DatasetFixtureTest.php';
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit executionOrder="random" resolveDependencies="true"><testsuites><testsuite name="Fixtures"><file>' . $fixture . '</file></testsuite></testsuites></phpunit>');
        $this->runHelper(['discover', $this->directory, '-c', $configuration]);
        $discovery = \BackendTestRunner::readJson($this->directory . '/discovery.json');
        self::assertContains('--random-seed=' . $discovery['seed'], $discovery['arguments']);
        self::assertContains('--order-by=random', $discovery['arguments']);
    }

    public function testWorkerCrashFailsWithoutSuccessManifest(): void
    {
        $fixture = dirname(__DIR__, 5) . '/tests/Fixtures/BackendRunner/CrashFixtureTest.php';
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit><testsuites><testsuite name="Fixtures"><file>' . $fixture . '</file></testsuite></testsuites></phpunit>');
        $this->runHelper(['discover', $this->directory, '-c', $configuration]);
        \BackendTestRunner::writeJson($this->directory . '/ordinary.json', ['files' => [$fixture], 'processes' => 1, 'batch' => 1]);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/scripts/backend-test-runner.php', 'run', $this->directory, 'ordinary']);
        $process->setTimeout(30);
        $process->run();
        self::assertNotSame(0, $process->getExitCode());
        self::assertFileDoesNotExist($this->directory . '/ordinary.result.json');
        $logs = glob($this->directory . '/ordinary.started/*.log') ?: [];
        self::assertCount(1, $logs);
        self::assertStringEndsWith(CrashFixtureTest::class . "::testWorkerTerminates\n", (string) file_get_contents($logs[0]), 'The last line names the test the process stopped in.');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidArtifacts(): iterable
    {
        foreach (['missing report', 'stale result', 'changed report', 'missing lane', 'overlap', 'malformed manifest', 'coverage hash'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('invalidArtifacts')]
    public function testFinalizationRejectsInvalidArtifacts(string $case): void
    {
        $fixture = '/fixture.php';
        \BackendTestRunner::writeJson($this->directory . '/discovery.json', ['files' => [$fixture => ['A::test']], 'coverage' => $case === 'coverage hash', 'runId' => 'current', 'coverageFilter' => $case === 'coverage hash' ? self::coverageFilter([]) : null]);
        $manifest = ['files' => [$fixture], 'processes' => 1, 'batch' => 1];
        \BackendTestRunner::writeJson($this->directory . '/ordinary.json', $manifest);
        $report = $this->directory . '/ordinary.junit.xml';
        file_put_contents($report, '<testsuite><testcase classname="A" name="test"/></testsuite>');
        $result = ['status' => 0, 'runId' => $case === 'stale result' ? 'stale' : 'current', 'hashes' => ['junit' => hash_file('xxh3', $report)]];
        if ($case === 'coverage hash') {
            file_put_contents($this->directory . '/ordinary.cov', 'corrupt');
            $result['hashes']['coverage'] = 'obsolete';
        }
        \BackendTestRunner::writeJson($this->directory . '/ordinary.result.json', $result);
        if ($case === 'missing report') {
            unlink($report);
        } elseif ($case === 'changed report') {
            file_put_contents($report, '<testsuite/>');
        } elseif ($case === 'missing lane') {
            unlink($this->directory . '/ordinary.json');
        } elseif ($case === 'overlap') {
            \BackendTestRunner::writeJson($this->directory . '/other.json', $manifest);
            copy($report, $this->directory . '/other.junit.xml');
            \BackendTestRunner::writeJson($this->directory . '/other.result.json', $result);
        } elseif ($case === 'malformed manifest') {
            file_put_contents($this->directory . '/ordinary.json', '{');
        }
        $this->expectException(\Throwable::class);
        \BackendTestRunner::finalize($this->directory);
    }

    public function testFinalizationFailsOnLockOrdersOfTwoLanesThatCanDeadlock(): void
    {
        $this->writeLockOrders();
        $this->expectOutputString("Lock orders: 2 recorded, 1 conflicts with an account deletion, 0 others, 1 statements not read; lock-orders.json\n");
        try {
            \BackendTestRunner::finalize($this->directory);
            self::fail('The run must fail.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("Two transactions can deadlock:\n  App\\Writer::run\n    holds loves FOR UPDATE", $error->getMessage());
        }
        $report = \BackendTestRunner::readJson($this->directory . '/lock-orders.json');
        self::assertCount(1, $report['problems']);
        self::assertSame(['conflicts' => 0, 'tables' => []], $report['others']);
        self::assertSame(['EXPLAIN' => 'unknown'], $report['unread']);
        self::assertFileDoesNotExist($this->directory . '/finalize.json');
    }

    public function testFinalizationRefusesChangedLockOrders(): void
    {
        $this->writeLockOrders();
        file_put_contents($this->directory . '/second.locks.json', '{"orders":[],"owned":{},"unread":{}}');
        $this->expectExceptionMessage('Changed lock orders: second');
        \BackendTestRunner::finalize($this->directory);
    }

    public function testACompleteRunWithoutAnAccountDeletionFails(): void
    {
        $this->writeLockOrders('App\\Renamed::delete', complete: true);
        $this->expectOutputRegex('/0 conflicts with an account deletion, 1 others/');
        $this->expectExceptionMessage('No transaction was recorded under the name of the account deletion');
        \BackendTestRunner::finalize($this->directory);
    }

    #[DataProvider('completeness')]
    public function testACompleteRunNamesADatabaseLaneWithoutARecord(bool $complete): void
    {
        $this->writeLockOrders(complete: $complete);
        \BackendTestRunner::writeJson($this->directory . '/first.json', ['files' => ['/first.php'], 'processes' => 1, 'batch' => 1, 'services' => true]);
        $this->writeLaneResult($this->directory, 'first', 'First');
        $this->expectOutputRegex('/^Lock orders: 1 recorded/');
        if ($complete) {
            $this->expectExceptionMessage('These lanes have a database and recorded no transaction: first.');
        }
        \BackendTestRunner::finalize($this->directory);
        self::assertFileExists($this->directory . '/finalize.json');
    }

    /** @return iterable<string, array{bool}> */
    public static function completeness(): iterable
    {
        yield 'every test' => [true];
        yield 'selected files' => [false];
    }

    /** Two lanes with a writer and an account deletion that lock an account and a love in opposite orders. */
    private function writeLockOrders(string $deletion = LockOrders::ACCOUNT_DELETION[1], bool $complete = false): void
    {
        \BackendTestRunner::writeJson($this->directory . '/discovery.json', ['files' => ['/first.php' => ['First::test'], '/second.php' => ['Second::test']], 'coverage' => false, 'runId' => 'current', 'complete' => $complete]);
        foreach (['first' => ['App\Writer::run', 'loves', 'users'], 'second' => [$deletion, 'users', 'loves']] as $lane => [$opener, $held, $wanted]) {
            $class = ucfirst($lane);
            \BackendTestRunner::writeJson($this->directory . '/' . $lane . '.json', ['files' => ['/' . $lane . '.php'], 'processes' => 1, 'batch' => 1]);
            $locks = $this->directory . '/' . $lane . '.locks.json';
            \BackendTestRunner::writeJson($locks, [
                'orders' => [['opener' => $opener, 'steps' => array_map(static fn(string $table): array => ['source' => $table, 'locks' => [$table => 'FOR UPDATE'], 'waits' => true, 'without' => [], 'after' => [], 'statement' => $table], [$held, $wanted])]],
                'owned' => [],
                'unread' => ['EXPLAIN' => 'unknown'],
            ]);
            $this->writeLaneResult($this->directory, $lane, $class, ['locks' => hash_file('xxh3', $locks)]);
        }
    }

    public function testCorruptCoverageIsRejectedBeforePublishing(): void
    {
        $fixture = '/test.php';
        \BackendTestRunner::writeJson($this->directory . '/discovery.json', ['files' => [$fixture => ['A::test']], 'coverage' => true, 'runId' => 'current', 'coverageFilter' => self::coverageFilter([])]);
        \BackendTestRunner::writeJson($this->directory . '/ordinary.json', ['files' => [$fixture], 'processes' => 1, 'batch' => 1]);
        file_put_contents($this->directory . '/ordinary.junit.xml', '<testsuite><testcase classname="A" name="test"/></testsuite>');
        file_put_contents($this->directory . '/ordinary.cov', 'corrupt');
        \BackendTestRunner::writeJson($this->directory . '/ordinary.result.json', ['status' => 0, 'runId' => 'current', 'hashes' => ['junit' => hash_file('xxh3', $this->directory . '/ordinary.junit.xml'), 'coverage' => hash_file('xxh3', $this->directory . '/ordinary.cov')]]);
        $this->expectException(FileCouldNotBeReadException::class);
        \BackendTestRunner::finalize($this->directory);
    }

    public function testLaneConfigurationPreservesRelativePaths(): void
    {
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit bootstrap="bootstrap.php" cacheDirectory="cache" extensionsDirectory="extensions"><source baseline="baseline.xml"><include><directory>source</directory></include></source><php><includePath>includes</includePath></php><testsuites><testsuite name="original"><file>original.php</file></testsuite></testsuites></phpunit>');
        $target = $this->directory . '/lane.xml';
        \BackendTestRunner::laneConfiguration(['config' => $configuration], ['/absolute/test.php'], $target, $this->directory . '/ordinary.started');
        $document = new \DOMDocument();
        self::assertTrue($document->load($target));
        foreach (['bootstrap' => 'bootstrap.php', 'cacheDirectory' => 'cache', 'extensionsDirectory' => 'extensions'] as $attribute => $path) {
            self::assertSame($this->directory . '/' . $path, $document->documentElement->getAttribute($attribute));
        }
        self::assertSame($this->directory . '/baseline.xml', $document->getElementsByTagName('source')->item(0)->getAttribute('baseline'));
        self::assertSame($this->directory . '/includes', $document->getElementsByTagName('includePath')->item(0)->textContent);
        self::assertSame($this->directory . '/source', $document->getElementsByTagName('directory')->item(0)->textContent);
        self::assertSame('/absolute/test.php', $document->getElementsByTagName('file')->item(0)->textContent);
        self::assertSame(0, $document->getElementsByTagName('coverage')->length);
    }

    /** @return iterable<string, array{string}> */
    public static function coverageElements(): iterable
    {
        yield 'no coverage element' => [''];
        yield 'coverage element with a report' => ['<coverage ignoreDeprecatedCodeUnits="true"><report><text outputFile="report.txt"/></report></coverage>'];
    }

    #[DataProvider('coverageElements')]
    public function testCoverageLaneReadsTheShippedCacheAndLeavesUncoveredFilesToFinalization(string $coverage): void
    {
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit cacheDirectory="cache">' . $coverage . '<testsuites><testsuite name="original"><file>original.php</file></testsuite></testsuites></phpunit>');
        $target = $this->directory . '/lane.xml';
        \BackendTestRunner::laneConfiguration(['config' => $configuration], ['/absolute/test.php'], $target, $this->directory . '/ordinary.started', $this->directory . '/run/phpunit-cache');
        $document = new \DOMDocument();
        self::assertTrue($document->load($target));
        self::assertSame($this->directory . '/run/phpunit-cache', $document->documentElement->getAttribute('cacheDirectory'));
        $elements = $document->getElementsByTagName('coverage');
        self::assertSame(1, $elements->length);
        self::assertSame('false', $elements->item(0)->getAttribute('includeUncoveredFiles'));
        self::assertSame(0, $document->getElementsByTagName('report')->length);
        if ($coverage !== '') {
            self::assertSame('true', $elements->item(0)->getAttribute('ignoreDeprecatedCodeUnits'));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function coverageReports(): iterable
    {
        yield 'with coverage reports' => [true];
        yield 'without coverage reports' => [false];
    }

    #[DataProvider('coverageReports')]
    public function testDiscoveryWarmsTheCoverageCacheOnlyForCoverageReports(bool $reports): void
    {
        $fixture = dirname(__DIR__, 5) . '/tests/Fixtures/BackendRunner/DatasetFixtureTest.php';
        mkdir($this->directory . '/src');
        file_put_contents($this->directory . '/src/Covered.php', "<?php\nfunction covered(): int\n{\n    return 1;\n}\n");
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit><testsuites><testsuite name="Fixtures"><file>' . $fixture . '</file></testsuite></testsuites><source><include><directory>' . $this->directory . '/src</directory></include></source></phpunit>');
        $run = $this->directory . '/run';
        $this->runHelper(['discover', $run, '-c', $configuration, ...($reports ? ['--coverage-text=' . $this->directory . '/report.txt'] : [])]);
        $discovery = \BackendTestRunner::readJson($run . '/discovery.json');
        if ($reports) {
            self::assertSame(
                ['files' => [realpath($this->directory . '/src/Covered.php')], 'useAnnotationsForIgnoringCode' => true, 'ignoreDeprecatedCode' => false],
                $discovery['coverageFilter'],
            );
            self::assertNotSame([], glob($run . '/phpunit-cache/code-coverage/*'));
        } else {
            self::assertNull($discovery['coverageFilter']);
            self::assertDirectoryDoesNotExist($run . '/phpunit-cache');
        }
    }

    public function testSuiteBootstrapConfigurationIsRejected(): void
    {
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit><testsuites><testsuite name="original" bootstrap="bootstrap.php"><file>test.php</file></testsuite></testsuites></phpunit>');
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/scripts/backend-test-runner.php', 'discover', $this->directory, '-c', $configuration]);
        $process->run();
        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('Suite bootstrap configuration is unsupported', $process->getErrorOutput());
        self::assertFileDoesNotExist($this->directory . '/discovery.json');
    }

    public function testSerializedCoverageMergeKeepsUncoveredLinesAndExcludedFiles(): void
    {
        $source = <<<'PHP_SOURCE'
<?php
function firstCovered(): int
{
    return 1;
}
function secondCovered(): int
{
    return 2;
}
function remainsUncovered(): int
{
    return 3;
}
function classifiedAsDead(): int
{
    return 4;
}
PHP_SOURCE;
        file_put_contents($this->directory . '/included.php', $source);
        file_put_contents($this->directory . '/other.php', "<?php\nfunction otherCovered(): int\n{\n    return 5;\n}\n");
        file_put_contents($this->directory . '/unloaded.php', "<?php\nfunction neverLoaded(): int\n{\n    return 6;\n}\n");
        file_put_contents($this->directory . '/excluded.php', '<?php function excluded(): int { return 4; }');
        $text = $this->directory . '/coverage/report.txt';
        $clover = $this->directory . '/coverage/clover.xml';
        $this->writeCoverageDiscovery(['/first.php' => ['A::test'], '/second.php' => ['B::test']], ['included.php', 'other.php', 'unloaded.php'], ['--coverage-text' => $text, '--coverage-clover' => $clover]);
        foreach (['first' => ['A::test', 4], 'second' => ['B::test', 8]] as $lane => [$identity, $coveredLine]) {
            $lines = [4 => null, 8 => null, 12 => [], 16 => $lane === 'first' ? [] : null];
            $lines[$coveredLine] = [0 => 1];
            // The lanes loaded different files: only the second one loaded other.php.
            $this->writeCoverageLane($lane, $identity, ['included.php' => $lines, ...($lane === 'second' ? ['other.php' => [4 => [0 => 1]]] : [])]);
        }
        \BackendTestRunner::seedUncoveredFiles($this->directory);
        \BackendTestRunner::finalize($this->directory);
        self::assertMatchesRegularExpression('/Lines:\s+60\.00% \(3\/5\)/', (string) file_get_contents($text));
        $document = new \DOMDocument();
        self::assertTrue($document->load($clover));
        $counts = [];
        foreach ($document->getElementsByTagName('file') as $file) {
            foreach ($file->getElementsByTagName('line') as $line) {
                $counts[basename($file->getAttribute('name'))][(int) $line->getAttribute('num')] = (int) $line->getAttribute('count');
            }
        }
        ksort($counts);
        self::assertSame(['included.php' => [4 => 1, 8 => 1, 12 => 0], 'other.php' => [4 => 1], 'unloaded.php' => [4 => 0]], $counts);
        self::assertSame(['status' => 0, 'runId' => 'current', 'identities' => [], 'count' => 0, 'hashes' => ['coverage' => hash_file('xxh3', $this->directory . '/uncovered.cov')]], \BackendTestRunner::readJson($this->directory . '/uncovered.result.json'));
    }

    /** @return iterable<string, array{array<string, array<string, array<int, ?array<int, int>>>>, string}> */
    public static function lanesOutsideTheCoverageFilter(): iterable
    {
        yield 'different base path' => [['first' => ['a/first.php' => [3 => [0 => 1]]], 'second' => ['b/second.php' => [3 => [0 => 1]]]], 'Coverage base paths differ.'];
        yield 'file outside the filter' => [['first' => ['a/first.php' => [3 => [0 => 1]], 'a/outside.php' => [3 => [0 => 1]]], 'second' => ['b/second.php' => [3 => [0 => 1]]]], 'Coverage outside the source filter: first'];
    }

    /** @param array<string, array<string, array<int, ?array<int, int>>>> $lanes */
    #[DataProvider('lanesOutsideTheCoverageFilter')]
    public function testFinalizationRejectsLaneCoverageOutsideTheSourceFilter(array $lanes, string $message): void
    {
        $this->writeCoverageDiscovery(['/first.php' => ['A::test'], '/second.php' => ['B::test']], ['a/first.php', 'b/second.php']);
        foreach ($lanes as $lane => $lines) {
            $this->writeCoverageLane($lane, $lane === 'first' ? 'A::test' : 'B::test', $lines);
        }
        \BackendTestRunner::seedUncoveredFiles($this->directory);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        \BackendTestRunner::finalize($this->directory);
    }

    /** @return iterable<string, array{string}> */
    public static function damagedSeeds(): iterable
    {
        yield 'changed' => ['changed'];
        yield 'missing' => ['missing'];
    }

    #[DataProvider('damagedSeeds')]
    public function testFinalizationRejectsAnUncoveredFileSeedThatDoesNotMatchItsRecord(string $damage): void
    {
        file_put_contents($this->directory . '/covered.php', "<?php\nfunction covered(): int\n{\n    return 1;\n}\n");
        file_put_contents($this->directory . '/unloaded.php', "<?php\nfunction unloaded(): int\n{\n    return 2;\n}\n");
        $this->writeCoverageDiscovery(['/ordinary.php' => ['A::test']], ['covered.php', 'unloaded.php']);
        $this->writeCoverageLane('ordinary', 'A::test', ['covered.php' => [4 => [0 => 1]]]);
        \BackendTestRunner::seedUncoveredFiles($this->directory);
        if ($damage === 'changed') {
            file_put_contents($this->directory . '/uncovered.cov', 'changed');
        } else {
            unlink($this->directory . '/uncovered.cov');
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing or changed coverage artifact: uncovered');
        \BackendTestRunner::finalize($this->directory);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function conflictingCoverageOptions(): iterable
    {
        foreach (['--coverage-text', '--coverage-clover'] as $report) {
            yield $report . ' before disabling' => [[$report . '=coverage/report', '--no-coverage']];
            yield $report . ' after disabling' => [['--no-coverage', $report . '=coverage/report']];
        }
    }

    /** @param list<string> $arguments */
    #[DataProvider('conflictingCoverageOptions')]
    public function testConflictingCoverageOptionsAreRejected(array $arguments): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot combine --no-coverage with coverage report options.');
        try {
            \BackendTestRunner::discover($this->directory, $arguments);
        } finally {
            self::assertFileDoesNotExist($this->directory . '/discovery.json');
        }
    }

    public function testFinalizationReportsACoverageLaneThatFailedBeforeWritingCoverage(): void
    {
        file_put_contents($this->directory . '/included.php', "<?php\nfunction covered(): int\n{\n    return 1;\n}\n");
        $this->writeCoverageDiscovery(['/ordinary.php' => ['A::test']], ['included.php']);
        $this->writeCoverageLane('ordinary', 'A::test', ['included.php' => [4 => [0 => 1]]]);
        unlink($this->directory . '/ordinary.cov');
        $record = \BackendTestRunner::readJson($this->directory . '/ordinary.result.json');
        \BackendTestRunner::writeJson($this->directory . '/ordinary.result.json', ['status' => 255] + $record);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/scripts/backend-test-runner.php', 'finalize', $this->directory]);
        $process->setTimeout(120);
        $process->run();
        self::assertSame(1, $process->getExitCode());
        self::assertSame('Failed or stale lane: ordinary' . PHP_EOL, $process->getErrorOutput());
        self::assertFileDoesNotExist($this->directory . '/finalize.json');
    }

    public function testFailedCoverageReportPublicationDoesNotFinalizeSuccessfully(): void
    {
        file_put_contents($this->directory . '/included.php', "<?php\nfunction covered(): int\n{\n    return 1;\n}\n");
        $target = $this->directory . '/coverage/report.txt';
        mkdir($target, 0700, true);
        $this->writeCoverageDiscovery(['/ordinary.php' => ['A::test']], ['included.php'], ['--coverage-text' => $target]);
        $this->writeCoverageLane('ordinary', 'A::test', ['included.php' => [4 => [0 => 1]]]);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/scripts/backend-test-runner.php', 'finalize', $this->directory]);
        $process->setTimeout(120);
        $process->run();
        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('Could not publish coverage report: ' . $target, $process->getErrorOutput());
        self::assertDirectoryExists($target);
        self::assertFileExists($target . '.tmp-current');
        self::assertFileDoesNotExist($this->directory . '/finalize.json');
    }

    public function testShardsOfOneDiscoveryMergeIntoTheReportsOfASingleRun(): void
    {
        mkdir($this->directory . '/src');
        mkdir($this->directory . '/tests');
        foreach (['First' => 1, 'Second' => 2, 'Unloaded' => 3] as $name => $value) {
            file_put_contents($this->directory . '/src/' . $name . '.php', "<?php\nfunction shard" . $name . "(): int\n{\n    return " . $value . ";\n}\n");
        }
        foreach (['First', 'Second'] as $name) {
            file_put_contents($this->directory . '/tests/Shard' . $name . 'Test.php', <<<PHP_SOURCE
                <?php
                final class Shard{$name}Test extends \\PHPUnit\\Framework\\TestCase
                {
                    public function testCovers(): void
                    {
                        require_once dirname(__DIR__) . '/src/{$name}.php';
                        self::assertGreaterThan(0, shard{$name}());
                        self::assertSame('1', ini_get('swoole.enable_fiber_mock'), 'Xdebug must see coroutine switches.');
                    }
                }
                PHP_SOURCE);
        }
        $configuration = $this->directory . '/phpunit.xml';
        file_put_contents($configuration, '<phpunit executionOrder="random"><testsuites><testsuite name="Fixtures"><directory>' . $this->directory . '/tests</directory></testsuite></testsuites><source><include><directory>' . $this->directory . '/src</directory></include></source></phpunit>');
        $runId = str_repeat('0123456789abcdef', 2);
        $discover = function (string $run, string $reports) use ($configuration, $runId): void {
            $this->runHelper(['discover', $run, '-c', $configuration, '--random-seed=4242', '--run-id=' . $runId, '--coverage-text=' . $reports . '/report.txt', '--coverage-clover=' . $reports . '/clover.xml']);
            $tests = array_keys(\BackendTestRunner::readJson($run . '/discovery.json')['files']);
            sort($tests);
            foreach (['first' => $tests[0], 'second' => $tests[1]] as $lane => $file) {
                \BackendTestRunner::writeJson($run . '/' . $lane . '.json', ['files' => [$file], 'processes' => 1, 'batch' => 1, 'services' => true, 'privileged' => true]);
            }
        };
        $single = $this->directory . '/single';
        $discover($single, $this->directory . '/single-reports');
        $shards = [$this->directory . '/shard-1', $this->directory . '/shard-2'];
        foreach ($shards as $shard) {
            $discover($shard, $this->directory . '/merged-reports');
        }
        self::assertSame($runId, \BackendTestRunner::readJson($shards[0] . '/discovery.json')['runId']);
        self::assertFileEquals($shards[0] . '/discovery.json', $shards[1] . '/discovery.json');
        foreach (['first' => [$single, $shards[0]], 'second' => [$single, $shards[1]]] as $lane => $runs) {
            foreach ($runs as $run) {
                $this->runHelper(['run', $run, $lane], ['XDEBUG_MODE' => 'coverage']);
            }
        }
        $merged = $this->directory . '/merged';
        $this->runHelper(['merge', $merged, ...$shards]);
        foreach ([$single, $merged] as $run) {
            $this->runHelper(['finalize', $run]);
        }
        self::assertSame(\BackendTestRunner::readJson($single . '/finalize.json'), \BackendTestRunner::readJson($merged . '/finalize.json'));
        self::assertSame(2, \BackendTestRunner::readJson($merged . '/finalize.json')['count']);
        $report = static fn(string $path): string => preg_replace(['/ (?:generated|timestamp)="\d+"/', '/^\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/m'], '', (string) file_get_contents($path));
        foreach (['report.txt', 'clover.xml'] as $name) {
            self::assertSame($report($this->directory . '/single-reports/' . $name), $report($this->directory . '/merged-reports/' . $name), $name);
        }
        self::assertMatchesRegularExpression('/Lines:\s+66\.66% \(2\/3\)/', (string) file_get_contents($this->directory . '/merged-reports/report.txt'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function shardsThatDoNotFormOneRun(): iterable
    {
        yield 'lane that no shard ran' => ['missing lane', 'Lanes that no shard ran: second'];
        yield 'lane in two shards' => ['lane twice', 'Lane ran in more than one shard: first'];
        yield 'different discovery' => ['different discovery', 'Shard discoveries differ: shard-2'];
        yield 'changed lane manifest' => ['changed manifest', 'Shard lane manifests differ: shard-2'];
        yield 'another stack lane count' => ['extra lane', 'Shard lane manifests differ: shard-2'];
        yield 'changed report' => ['changed report', 'Changed JUnit artifact: second'];
    }

    #[DataProvider('shardsThatDoNotFormOneRun')]
    public function testMergeRejectsShardsThatDoNotFormOneRun(string $case, string $message): void
    {
        $shards = [$this->directory . '/shard-1', $this->directory . '/shard-2'];
        foreach ($shards as $index => $shard) {
            mkdir($shard);
            \BackendTestRunner::writeJson($shard . '/discovery.json', ['files' => ['/first.php' => ['A::test'], '/second.php' => ['B::test']], 'coverage' => false, 'runId' => $case === 'different discovery' && $index === 1 ? 'other' : 'current', 'reports' => []]);
            foreach (['first', 'second'] as $lane) {
                \BackendTestRunner::writeJson($shard . '/' . $lane . '.json', ['files' => ['/' . $lane . '.php'], 'processes' => $case === 'changed manifest' && $index === 1 ? 2 : 1, 'batch' => 1]);
            }
        }
        if ($case === 'extra lane') {
            \BackendTestRunner::writeJson($shards[1] . '/third.json', ['files' => [], 'processes' => 1, 'batch' => 1]);
        }
        foreach (['first' => [$shards[0], 'A'], 'second' => [$shards[1], 'B']] as $lane => [$shard, $class]) {
            if ($case === 'missing lane' && $lane === 'second') {
                continue;
            }
            $this->writeLaneResult($shard, $lane, $class);
        }
        if ($case === 'lane twice') {
            $this->writeLaneResult($shards[1], 'first', 'A');
        }
        if ($case === 'changed report') {
            file_put_contents($shards[1] . '/second.junit.xml', '<testsuite/>');
        }
        $merged = $this->directory . '/merged';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        try {
            \BackendTestRunner::merge($merged, $shards);
            \BackendTestRunner::seedUncoveredFiles($merged);
            \BackendTestRunner::finalize($merged);
        } finally {
            if ($case !== 'changed report') {
                self::assertFileDoesNotExist($merged . '/discovery.json');
            }
        }
    }

    /** @param array<string, string|false> $hashes of reports beside the JUnit report */
    private function writeLaneResult(string $run, string $lane, string $class, array $hashes = []): void
    {
        $report = $run . '/' . $lane . '.junit.xml';
        file_put_contents($report, '<testsuite><testcase classname="' . $class . '" name="test"/></testsuite>');
        \BackendTestRunner::writeJson($run . '/' . $lane . '.result.json', ['status' => 0, 'runId' => 'current', 'identities' => [$class . '::test'], 'count' => 1, 'hashes' => ['junit' => hash_file('xxh3', $report), ...$hashes]]);
    }

    /**
     * @param list<string> $files
     * @return array{files: list<string>, useAnnotationsForIgnoringCode: bool, ignoreDeprecatedCode: bool}
     */
    private static function coverageFilter(array $files): array
    {
        return ['files' => $files, 'useAnnotationsForIgnoringCode' => true, 'ignoreDeprecatedCode' => false];
    }

    /**
     * @param array<string, list<string>> $tests
     * @param list<string> $sources source files relative to the test directory
     * @param array<string, string> $reports
     */
    private function writeCoverageDiscovery(array $tests, array $sources, array $reports = []): void
    {
        $absolute = array_map(fn(string $source): string => $this->directory . '/' . $source, $sources);
        \BackendTestRunner::writeJson($this->directory . '/discovery.json', ['files' => $tests, 'coverage' => true, 'runId' => 'current', 'reports' => $reports, 'coverageFilter' => self::coverageFilter($absolute)]);
    }

    /** @param array<string, array<int, ?array<int, int>>> $lines line coverage by source file relative to the test directory */
    private function writeCoverageLane(string $lane, string $identity, array $lines): void
    {
        \BackendTestRunner::writeJson($this->directory . '/' . $lane . '.json', ['files' => ['/' . $lane . '.php'], 'processes' => 1, 'batch' => 1]);
        $report = $this->directory . '/' . $lane . '.junit.xml';
        file_put_contents($report, '<testsuite><testcase classname="' . explode('::', $identity)[0] . '" name="test"/></testsuite>');
        $data = new ProcessedCodeCoverageData();
        $data->setLineCoverage($lines);
        $coverage = $this->directory . '/' . $lane . '.cov';
        $this->writeCoverage($coverage, $data, $identity);
        \BackendTestRunner::writeJson($this->directory . '/' . $lane . '.result.json', ['status' => 0, 'runId' => 'current', 'hashes' => ['junit' => hash_file('xxh3', $report), 'coverage' => hash_file('xxh3', $coverage)]]);
    }

    private function writeCoverage(string $path, ProcessedCodeCoverageData $data, string $identity): void
    {
        $data->setTestIds([$identity]);
        foreach ($data->coveredFiles() as $file) {
            $data->renameFile($file, $this->directory . '/' . $file);
        }
        $driver = $this->createStub(Driver::class);
        $driver->method('name')->willReturn('fixture');
        $driver->method('version')->willReturn('1');
        $driver->method('granularity')->willReturn(Granularity::Line);
        $coverage = new CodeCoverage($driver, new Filter());
        $coverage->setData($data);
        $coverage->setTests([$identity => ['size' => 'small', 'status' => 'success', 'time' => 0.0]]);
        (new Serializer())->serialize($path, $coverage);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    private function runHelper(array $arguments, array $environment = []): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 5) . '/scripts/backend-test-runner.php', ...$arguments], env: $environment);
        $process->setTimeout(120);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
    }
}
