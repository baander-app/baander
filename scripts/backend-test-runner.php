<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Tests\Support\LockOrder\LaneReport;
use App\Tests\Support\LockOrder\LockOrderMiddleware;
use App\Tests\Support\LockOrder\SchemaLocks;
use App\Tests\Support\RunningTestRecorder;
use Baander\DevCi\Backend\LockOrders;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\TextUI\Configuration\Builder;
use PHPUnit\TextUI\Configuration\SourceMapper;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\Facade;
use SebastianBergmann\CodeCoverage\Serialization\Merger;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use SebastianBergmann\CodeCoverage\Util\PathReducer;

final class BackendTestRunner
{
    /** PHPUnit's cache directory in the run directory: discovery warms its static-analysis cache, and every lane reads it. */
    public const string COVERAGE_CACHE = 'phpunit-cache';

    /** The serialized coverage and result record of the filter files that no lane loaded. */
    public const string UNCOVERED = 'uncovered';

    /** The suffixes of a lane's reports; Runtime::LANE_REPORTS copies the same files out of a lane. */
    private const array LANE_REPORTS = ['.junit.xml', '.cov', '.locks.json', '.result.json'];
    /** The suffix of the directory that holds each test process's log of started tests; Runtime::collectLane() copies it. */
    private const string STARTED_TESTS = '.started';
    /** The suffix of the directory in which each test process records the statements of its transactions. */
    private const string TRANSACTIONS = '.transactions';
    /** The lock order conflicts of a finalized run, with the statements the reader did not understand. */
    private const string LOCK_ORDERS = 'lock-orders';
    private const string ACCEPTED_LOCK_ORDERS = '/tests/Fixtures/LockOrder/accepted.json';

    public static function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('Missing manifest: ' . $path);
        }
        $value = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new RuntimeException('Invalid manifest: ' . $path);
        }
        return $value;
    }

    public static function writeJson(string $path, array $value): void
    {
        file_put_contents($path, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
    }

    private static function xml(string $path): DOMDocument
    {
        if (!is_file($path)) {
            throw new RuntimeException('Missing XML report: ' . $path);
        }
        $document = new DOMDocument();
        if (!$document->load($path, LIBXML_NONET)) {
            throw new RuntimeException('Invalid XML report: ' . $path);
        }
        return $document;
    }

    private static function process(array $command): int
    {
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
        if ($process === false) {
            throw new RuntimeException('Could not start test process.');
        }
        return proc_close($process);
    }

    public static function observed(string $path): array
    {
        $identities = [];
        foreach (self::xml($path)->getElementsByTagName('testcase') as $test) {
            $name = $test->getAttribute('name');
            if (preg_match('/^(.*?) with data set (?:#(\d+)|"(.*)")$/s', $name, $match)) {
                $name = $match[1] . '#' . (($match[2] ?? '') !== '' ? $match[2] : $match[3]);
            }
            $identities[] = str_replace('.', '\\', $test->getAttribute('classname')) . '::' . $name;
        }
        return $identities;
    }

    public static function equalIdentities(array $expected, array $observed): void
    {
        if ($expected === [] || count(array_unique($expected)) !== count($expected) || count(array_unique($observed)) !== count($observed)) {
            throw new RuntimeException('Empty or duplicate test identities.');
        }
        sort($expected);
        sort($observed);
        if ($expected !== $observed) {
            throw new RuntimeException('Missing or unexpected test identities: ' . json_encode([
                'missing' => array_values(array_diff($expected, $observed)),
                'unexpected' => array_values(array_diff($observed, $expected)),
            ], JSON_THROW_ON_ERROR));
        }
    }

    public static function discover(string $directory, array $input): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new RuntimeException('Cannot create run directory.');
        }
        $configuration = 'phpunit.xml.dist';
        $arguments = [];
        $reports = [];
        $noCoverage = false;
        $valueOptions = ['--filter', '--group', '--exclude-group', '--random-seed', '--order-by', '--coverage-filter'];
        $selectionOptions = ['--testsuite', '--exclude-testsuite'];
        $flags = ['--no-progress', '--display-all-issues', '--no-coverage', '--do-not-record-test-run-history', '--resolve-dependencies', '--do-not-resolve-dependencies'];
        $discoveryArguments = [];
        $selective = false;
        $runId = bin2hex(random_bytes(16));
        for ($i = 0; $i < count($input); $i++) {
            $argument = $input[$i];
            [$option, $value] = array_pad(explode('=', $argument, 2), 2, null);
            if ($option === '--run-id') {
                // Shards of one run pin the same id, so their discoveries are identical.
                if (preg_match('/^[0-9a-f]{32}$/D', (string) $value) !== 1) {
                    throw new RuntimeException('A run id is 32 lowercase hexadecimal digits.');
                }
                $runId = $value;
            } elseif (in_array($option, ['-c', '--configuration', ...$valueOptions, ...$selectionOptions, '--colors', '--coverage-text', '--coverage-clover'], true)) {
                $value ??= $input[++$i] ?? null;
                if ($value === null || $value === '') {
                    throw new RuntimeException('Missing option value: ' . $option);
                }
                if (in_array($option, ['-c', '--configuration'], true)) {
                    $configuration = $value;
                } elseif (in_array($option, ['--coverage-text', '--coverage-clover'], true)) {
                    $reports[$option] = $value;
                } else {
                    $selective = $selective || in_array($option, ['--filter', '--group', '--exclude-group', ...$selectionOptions], true);
                    $discoveryArguments[] = $option . '=' . $value;
                    if (!in_array($option, $selectionOptions, true)) {
                        $arguments[] = $option . '=' . $value;
                    }
                }
            } elseif (in_array($argument, $flags, true) || preg_match('/^--(?:do-not-)?fail-on-(?:warning|risky|deprecation|phpunit-deprecation|phpunit-notice|phpunit-warning|notice|skipped|incomplete|all-issues|empty-test-suite)$/', $argument)) {
                if ($argument === '--no-coverage') {
                    $noCoverage = true;
                } else {
                    $arguments[] = $argument;
                    $discoveryArguments[] = $argument;
                }
            } elseif (!str_starts_with($argument, '-') && file_exists($argument)) {
                $selective = true;
                $discoveryArguments[] = $argument;
            } else {
                throw new RuntimeException('Unsupported runner argument: ' . $argument);
            }
        }
        if ($noCoverage && $reports !== []) {
            throw new RuntimeException('Cannot combine --no-coverage with coverage report options.');
        }
        $configuration = realpath($configuration) ?: throw new RuntimeException('Configuration does not exist.');
        $original = self::xml($configuration);
        if ((new DOMXPath($original))->query('/phpunit/testsuites/testsuite[@bootstrap]')->length > 0) {
            throw new RuntimeException('Suite bootstrap configuration is unsupported by the lane runner.');
        }
        $order = $original->documentElement->getAttribute('executionOrder') ?: 'default';
        $seed = random_int(1, 2147483647);
        $explicitOrder = false;
        $explicitSeed = false;
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--order-by=')) {
                $order = substr($argument, strlen('--order-by='));
                $explicitOrder = true;
            }
            if (str_starts_with($argument, '--random-seed=')) {
                $seed = (int) substr($argument, strlen('--random-seed='));
                $explicitSeed = true;
            }
        }
        if (in_array('random', explode(',', $order), true)) {
            // PHPUnit checks CLI seed/order consistency before merging the XML configuration.
            if (!$explicitOrder) {
                $arguments[] = $discoveryArguments[] = '--order-by=' . $order;
            }
            if (!$explicitSeed) {
                $arguments[] = $discoveryArguments[] = '--random-seed=' . $seed;
            }
        } elseif ($explicitSeed) {
            throw new RuntimeException('A random seed requires random execution order.');
        }
        $status = self::process([PHP_BINARY, '-d', 'memory_limit=512M', 'vendor/bin/phpunit', '-c', $configuration, ...$discoveryArguments, '--no-coverage', '--list-tests-xml', $directory . '/discovery.xml']);
        if ($status !== 0) {
            throw new RuntimeException('Test discovery failed with status ' . $status);
        }
        $files = [];
        foreach (self::xml($directory . '/discovery.xml')->getElementsByTagName('testClass') as $class) {
            foreach ($class->getElementsByTagName('testMethod') as $test) {
                $files[$class->getAttribute('file')][] = $test->getAttribute('id');
            }
        }
        self::equalIdentities(array_merge(...array_values($files ?: [[]])), array_merge(...array_values($files ?: [[]])));
        $coverageFilter = null;
        if ($reports !== []) {
            $filters = array_values(array_filter($arguments, static fn(string $argument): bool => str_starts_with($argument, '--coverage-filter=')));
            $status = self::process([PHP_BINARY, '-d', 'memory_limit=512M', 'vendor/bin/phpunit', '-c', $configuration, ...$filters, '--cache-directory=' . $directory . '/' . self::COVERAGE_CACHE, '--warm-coverage-cache']);
            if ($status !== 0) {
                throw new RuntimeException('Coverage cache warm-up failed with status ' . $status);
            }
            $coverageFilter = self::coverageFilter($configuration, $filters);
        }
        self::writeJson($directory . '/discovery.json', ['files' => $files, 'arguments' => $arguments, 'config' => $configuration, 'seed' => $seed, 'coverage' => $reports !== [], 'reports' => $reports, 'coverageFilter' => $coverageFilter, 'runId' => $runId, 'complete' => !$selective && $configuration === realpath('phpunit.xml.dist')]);
    }

    /**
     * The files of PHPUnit's code coverage filter for the configuration, and the settings of the
     * static analysis that classifies their lines, resolved as the lanes resolve them.
     *
     * @param list<string> $filters
     * @return array{files: list<string>, useAnnotationsForIgnoringCode: bool, ignoreDeprecatedCode: bool}
     */
    private static function coverageFilter(string $configuration, array $filters): array
    {
        $settings = new Builder()->build(['--configuration', $configuration, ...$filters]);
        $files = new SourceMapper()->mapForCodeCoverage($settings->source()) |> array_keys(...);
        sort($files, SORT_STRING);
        return [
            'files' => $files,
            'useAnnotationsForIgnoringCode' => !$settings->disableCodeCoverageIgnore(),
            'ignoreDeprecatedCode' => $settings->ignoreDeprecatedCodeUnitsFromCodeCoverage(),
        ];
    }

    /**
     * @param string $started the directory for the test processes' logs of started tests
     * @param ?string $coverageCache the static-analysis cache discovery warmed, for a lane that collects coverage
     */
    public static function laneConfiguration(array $discovery, array $files, string $target, string $started, ?string $coverageCache = null): void
    {
        $document = self::xml($discovery['config']);
        $root = $document->documentElement;
        $base = dirname($discovery['config']);
        foreach (['bootstrap', 'cacheDirectory', 'extensionsDirectory'] as $attribute) {
            if ($root->hasAttribute($attribute) && !str_starts_with(trim($root->getAttribute($attribute)), '/') && !str_contains($root->getAttribute($attribute), '://')) {
                $root->setAttribute($attribute, $base . '/' . trim($root->getAttribute($attribute)));
            }
        }
        foreach ((new DOMXPath($document))->query('//directory | //file | /phpunit/php/includePath') as $element) {
            if (!str_starts_with(trim($element->textContent), '/') && !str_contains($element->textContent, '://')) {
                $element->nodeValue = $base . '/' . trim($element->textContent);
            }
        }
        foreach ((new DOMXPath($document))->query('/phpunit/source[@baseline]') as $source) {
            $path = trim($source->getAttribute('baseline'));
            if (!str_starts_with($path, '/') && !str_contains($path, '://')) {
                $source->setAttribute('baseline', $base . '/' . $path);
            }
        }
        foreach (iterator_to_array($root->childNodes) as $child) {
            if (in_array($child->nodeName, ['testsuites', 'logging', 'coverage'], true)) {
                // Keep coverage configuration and exclusions, but remove report destinations.
                if ($child->nodeName === 'coverage') {
                    foreach (iterator_to_array($child->childNodes) as $coverageChild) {
                        if ($coverageChild->nodeName === 'report') {
                            $child->removeChild($coverageChild);
                        }
                    }
                } else {
                    $root->removeChild($child);
                }
            }
        }
        if ($coverageCache !== null) {
            // Finalization seeds the filter files that no lane loaded, so a worker neither
            // analyses nor serializes the files it did not load.
            $root->setAttribute('cacheDirectory', $coverageCache);
            $coverage = (new DOMXPath($document))->query('/phpunit/coverage')->item(0) ?? $root->appendChild($document->createElement('coverage'));
            $coverage->setAttribute('includeUncoveredFiles', 'false');
        }
        $extensions = (new DOMXPath($document))->query('/phpunit/extensions')->item(0) ?? $root->appendChild($document->createElement('extensions'));
        $recorder = $extensions->appendChild($document->createElement('bootstrap'));
        $recorder->setAttribute('class', RunningTestRecorder::class);
        $parameter = $recorder->appendChild($document->createElement('parameter'));
        $parameter->setAttribute('name', 'directory');
        $parameter->setAttribute('value', $started);
        $suites = $root->appendChild($document->createElement('testsuites'));
        $suite = $suites->appendChild($document->createElement('testsuite'));
        $suite->setAttribute('name', 'BackendLane');
        foreach ($files as $file) {
            $entry = $suite->appendChild($document->createElement('file'));
            $entry->appendChild($document->createTextNode($file));
        }
        $document->save($target);
    }

    public static function run(string $directory, string $lane): void
    {
        self::validLane($lane);
        $discovery = self::readJson($directory . '/discovery.json');
        $manifest = self::readJson($directory . '/' . $lane . '.json');
        $expected = self::selected($discovery, $manifest);
        $config = dirname(__DIR__) . '/.backend-lane-' . $discovery['runId'] . '-' . $lane . '.xml';
        $prefix = $directory . '/' . $lane;
        $started = $prefix . self::STARTED_TESTS;
        if (!is_dir($started) && !mkdir($started)) {
            throw new RuntimeException('Cannot create ' . $started);
        }
        array_map(unlink(...), glob($started . '/*.log') ?: []);
        $transactions = $prefix . self::TRANSACTIONS;
        if (!is_dir($transactions) && !mkdir($transactions)) {
            throw new RuntimeException('Cannot create ' . $transactions);
        }
        array_map(unlink(...), LaneReport::records($transactions));
        putenv(LockOrderMiddleware::DIRECTORY . '=' . $transactions);
        self::laneConfiguration($discovery, $manifest['files'], $config, $started, $discovery['coverage'] ? $directory . '/' . self::COVERAGE_CACHE : null);
        foreach (self::LANE_REPORTS as $suffix) {
            if (is_file($prefix . $suffix)) {
                unlink($prefix . $suffix);
            }
        }
        // Swoole reports a coroutine switch to PHP's observers only with this setting. Without it
        // Xdebug pops another coroutine's frame, and the worker process crashes at a later call.
        $php = '-d memory_limit=512M' . ($discovery['coverage'] ? ' -d swoole.enable_fiber_mock=1' : '');
        $command = [PHP_BINARY, '-d', 'memory_limit=2G', 'vendor/bin/paratest', '-c', $config, ...$discovery['arguments'], '--processes=' . $manifest['processes'], '--max-batch-size=' . $manifest['batch'], '--passthru-php=' . $php, '--log-junit=' . $prefix . '.junit.xml'];
        if ($discovery['coverage']) {
            $command[] = '--coverage-php=' . $prefix . '.cov';
        }
        try {
            $status = self::process($command);
            $observed = self::observed($prefix . '.junit.xml');
            self::equalIdentities($expected, $observed);
            $hashes = ['junit' => self::artifactDigest($prefix . '.junit.xml')];
            if ($discovery['coverage']) {
                (new Unserializer())->unserialize($prefix . '.cov');
                $hashes['coverage'] = self::artifactDigest($prefix . '.cov');
            }
            try {
                if (self::reportLocks($transactions, $prefix . '.locks.json')) {
                    $hashes['locks'] = self::artifactDigest($prefix . '.locks.json');
                }
            } catch (Throwable $error) {
                fwrite(STDERR, 'Lock orders: ' . $error->getMessage() . PHP_EOL);
                $status = $status ?: 1;
            }
            self::writeJson($prefix . '.result.json', ['status' => $status, 'identities' => $observed, 'count' => count($observed), 'runId' => $discovery['runId'], 'hashes' => $hashes]);
            if ($status !== 0) {
                throw new RuntimeException('Lane failed with status ' . $status);
            }
        } finally {
            unlink($config);
        }
    }

    /** Writes the lock orders of the transactions a lane recorded; false when it recorded none, as a lane without a database. */
    private static function reportLocks(string $transactions, string $target): bool
    {
        $records = LaneReport::records($transactions);
        if ($records === []) {
            return false;
        }
        $connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse((string) getenv('DATABASE_URL')));
        self::writeJson($target, (new LaneReport(SchemaLocks::fromDatabase($connection)))->build($records));
        return true;
    }

    /**
     * Fails the run on a transaction that can deadlock with the deletion of an account and that the tracked list does
     * not accept. A run of every test also fails on an entry of the list that no transaction needs, and when the
     * recorder missed a lane or the deletion.
     *
     * @param list<array{orders: list<mixed>, owned: array<string, list<string>>, unread: array<string, string>}> $reports one per lane that recorded transactions
     * @param list<string> $silent the lanes with a database that recorded none
     */
    private static function checkLockOrders(string $directory, array $reports, array $silent, bool $complete): void
    {
        $accepted = self::readJson(dirname(__DIR__) . self::ACCEPTED_LOCK_ORDERS);
        $conflicts = LockOrders::conflicts($reports);
        $problems = [...LockOrders::problems($conflicts, $accepted), ...$complete ? LockOrders::unneeded($conflicts, $accepted) : []];
        if ($complete && $silent !== []) {
            $problems[] = 'These lanes have a database and recorded no transaction: ' . implode(', ', $silent) . '.';
        }
        if ($complete && !LockOrders::recordAccountDeletion($reports)) {
            $problems[] = 'No transaction was recorded under the name of the account deletion, ' . LockOrders::ACCOUNT_DELETION . ', so its conflicts were not checked.';
        }
        if ($reports !== []) {
            $orders = array_merge(...array_column($reports, 'orders'));
            $unread = array_merge(...array_column($reports, 'unread'));
            $others = LockOrders::others($conflicts);
            self::writeJson($directory . '/' . self::LOCK_ORDERS . '.json', ['problems' => $problems, 'others' => $others, 'unread' => $unread]);
            printf("Lock orders: %d recorded, %d conflicts with an account deletion, %d others, %d statements not read; %s.json\n", count($orders), count($conflicts) - $others['conflicts'], $others['conflicts'], count($unread), self::LOCK_ORDERS);
        }
        if ($problems !== []) {
            throw new RuntimeException(implode("\n\n", $problems) . "\n\n" . count($problems) . ' lock order problems; docs-book/part-2-developer-guide/testing/README.md says what to do.');
        }
    }

    /** The digest a lane result records for its JUnit report and serialized coverage, which finalization and the run comparison check. */
    public static function artifactDigest(string $path): string|false
    {
        return hash_file('xxh3', $path);
    }

    private static function validLane(string $lane): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $lane) || in_array($lane, ['discovery', 'finalize', self::LOCK_ORDERS, self::UNCOVERED], true)) {
            throw new RuntimeException('Invalid lane name.');
        }
    }

    private static function selected(array $discovery, array $manifest): array
    {
        if (!isset($manifest['files'], $manifest['processes'], $manifest['batch']) || !is_array($manifest['files']) || !is_int($manifest['processes']) || $manifest['processes'] < 1 || $manifest['processes'] > 8 || !is_int($manifest['batch']) || $manifest['batch'] < 1) {
            throw new RuntimeException('Invalid lane manifest.');
        }
        $expected = [];
        foreach ($manifest['files'] as $file) {
            if (!isset($discovery['files'][$file])) {
                throw new RuntimeException('Unknown lane file: ' . $file);
            }
            array_push($expected, ...$discovery['files'][$file]);
        }
        self::equalIdentities($expected, $expected);
        return $expected;
    }

    /** @return list<string> the lanes that have a manifest in the run directory */
    private static function lanes(string $directory): array
    {
        $lanes = [];
        foreach (glob($directory . '/*.json') ?: [] as $path) {
            $lane = basename($path, '.json');
            if (in_array($lane, ['discovery', 'finalize', self::LOCK_ORDERS], true) || str_ends_with($lane, '.result') || str_ends_with($lane, '.locks')) {
                continue;
            }
            self::validLane($lane);
            $lanes[] = $lane;
        }
        return $lanes;
    }

    /**
     * Joins the run directories of shards, each of which ran some lanes of one discovery, into
     * one run directory for finalize(). The shards must hold byte-equal discoveries and lane
     * manifests, and every lane must have run in exactly one of them; nothing is written
     * otherwise. finalize() then checks each lane's status, run id, identities and digests.
     *
     * @param list<string> $shards
     */
    public static function merge(string $directory, array $shards): void
    {
        if ($shards === []) {
            throw new RuntimeException('A merge needs at least one shard.');
        }
        $discovery = null;
        $manifests = null;
        $owners = [];
        foreach ($shards as $shard) {
            self::readJson($shard . '/discovery.json');
            $current = (string) file_get_contents($shard . '/discovery.json');
            if (($discovery ??= $current) !== $current) {
                throw new RuntimeException('Shard discoveries differ: ' . basename($shard));
            }
            $lanes = [];
            foreach (self::lanes($shard) as $lane) {
                $lanes[$lane] = (string) file_get_contents($shard . '/' . $lane . '.json');
            }
            ksort($lanes, SORT_STRING);
            if (($manifests ??= $lanes) !== $lanes) {
                throw new RuntimeException('Shard lane manifests differ: ' . basename($shard));
            }
            foreach (array_keys($lanes) as $lane) {
                if (!is_file($shard . '/' . $lane . '.result.json')) {
                    continue;
                }
                if (isset($owners[$lane])) {
                    throw new RuntimeException('Lane ran in more than one shard: ' . $lane);
                }
                $owners[$lane] = $shard;
            }
        }
        $unclaimed = array_diff(array_keys($manifests), array_keys($owners));
        if ($unclaimed !== []) {
            throw new RuntimeException('Lanes that no shard ran: ' . implode(', ', $unclaimed));
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new RuntimeException('Cannot create run directory.');
        }
        file_put_contents($directory . '/discovery.json', $discovery);
        foreach ($manifests as $lane => $manifest) {
            file_put_contents($directory . '/' . $lane . '.json', $manifest);
            foreach (self::LANE_REPORTS as $suffix) {
                if (is_file($owners[$lane] . '/' . $lane . $suffix) && !copy($owners[$lane] . '/' . $lane . $suffix, $directory . '/' . $lane . $suffix)) {
                    throw new RuntimeException('Cannot copy shard artifact: ' . $lane . $suffix);
                }
            }
        }
    }

    /** @return list<string> the absolute paths of the files that serialized coverage has data for */
    private static function coveredFiles(array $serialized): array
    {
        $base = rtrim($serialized['basePath'], '/');
        return array_map(
            static fn(string $file): string => str_starts_with($file, '/') ? $file : $base . '/' . $file,
            $serialized['codeCoverage']->coveredFiles(),
        );
    }

    private static function coverageMatchesRecord(string $prefix, array $result): bool
    {
        return is_file($prefix . '.cov') && isset($result['hashes']['coverage']) && self::artifactDigest($prefix . '.cov') === $result['hashes']['coverage'];
    }

    /** The serialized coverage of an artifact whose digest matches its result record. */
    private static function verifiedCoverage(string $prefix, array $result): string
    {
        if (!self::coverageMatchesRecord($prefix, $result)) {
            throw new RuntimeException('Missing or changed coverage artifact: ' . basename($prefix));
        }
        return $prefix . '.cov';
    }

    /**
     * Writes the uncovered-file seed: every filter file that no lane loaded, with all its
     * executable lines uncovered. Lanes run with includeUncoveredFiles="false", so the seed is
     * the only source of these files in the merged coverage. It carries the first lane's build
     * information, which the coverage merger compares, and a result record with its digest.
     * A failed, stale or changed lane is skipped here and rejected by finalize().
     */
    public static function seedUncoveredFiles(string $directory): void
    {
        $discovery = self::readJson($directory . '/discovery.json');
        if (!$discovery['coverage']) {
            return;
        }
        $loaded = [];
        $build = null;
        foreach (self::lanes($directory) as $lane) {
            $prefix = $directory . '/' . $lane;
            $result = self::readJson($prefix . '.result.json');
            if ($result['status'] !== 0 || $result['runId'] !== $discovery['runId'] || !self::coverageMatchesRecord($prefix, $result)) {
                continue;
            }
            $serialized = (new Unserializer())->unserialize($prefix . '.cov');
            $build ??= $serialized['buildInformation'];
            array_push($loaded, ...self::coveredFiles($serialized));
        }
        if ($build === null) {
            return;
        }
        $filter = $discovery['coverageFilter'];
        $data = self::uncoveredFiles(array_values(array_diff($filter['files'], $loaded)), $filter);
        // Relative to the common directory of all filter files, as the lanes' serialized paths are.
        $basePath = (new PathReducer())->reduce($data, $filter['files']);
        $seed = $directory . '/' . self::UNCOVERED;
        (new Serializer())->write($seed . '.cov', [
            'buildInformation' => $build,
            'basePath' => $basePath,
            'codeCoverage' => $data,
            'testResults' => [],
        ]);
        self::writeJson($seed . '.result.json', ['status' => 0, 'runId' => $discovery['runId'], 'identities' => [], 'count' => 0, 'hashes' => ['coverage' => self::artifactDigest($seed . '.cov')]]);
    }

    /**
     * Coverage data for files that no test loaded, seeded from static analysis the way PHPUnit
     * seeds them with includeUncoveredFiles. The driver collects nothing. It keeps
     * Driver::linesDependOnCompilation() true, as Xdebug does, so the executable lines are
     * classified as in the lanes.
     *
     * @param list<string> $files
     * @param array{useAnnotationsForIgnoringCode: bool, ignoreDeprecatedCode: bool} $settings
     */
    private static function uncoveredFiles(array $files, array $settings): ProcessedCodeCoverageData
    {
        $filter = new Filter();
        $filter->includeFiles($files);
        $coverage = new CodeCoverage(new class extends Driver {
            public function name(): string
            {
                return 'static analysis';
            }

            public function version(): string
            {
                return PHP_VERSION;
            }

            public function start(): void
            {
                throw new LogicException('The uncovered-file seed collects no coverage.');
            }

            public function stop(): RawCodeCoverageData
            {
                throw new LogicException('The uncovered-file seed collects no coverage.');
            }
        }, $filter);
        if ($settings['useAnnotationsForIgnoringCode']) {
            $coverage->enableAnnotationsForIgnoringCode();
        } else {
            $coverage->disableAnnotationsForIgnoringCode();
        }
        if ($settings['ignoreDeprecatedCode']) {
            $coverage->ignoreDeprecatedCode();
        } else {
            $coverage->doNotIgnoreDeprecatedCode();
        }
        $coverage->includeUncoveredFiles();
        return $coverage->getData();
    }

    public static function finalizeRun(string $directory): void
    {
        self::seedUncoveredFiles($directory);
        self::finalize($directory);
    }

    public static function finalize(string $directory): void
    {
        $discovery = self::readJson($directory . '/discovery.json');
        $expected = array_merge(...array_values($discovery['files']));
        $sources = $discovery['coverage'] ? array_fill_keys($discovery['coverageFilter']['files'], true) : [];
        $assigned = [];
        $observed = [];
        $coverage = [];
        $basePaths = [];
        $locks = [];
        $silent = [];
        foreach (self::lanes($directory) as $lane) {
            $manifest = self::readJson($directory . '/' . $lane . '.json');
            $selected = self::selected($discovery, $manifest);
            array_push($assigned, ...$selected);
            $result = self::readJson($directory . '/' . $lane . '.result.json');
            if ($result['status'] !== 0 || $result['runId'] !== $discovery['runId']) {
                throw new RuntimeException('Failed or stale lane: ' . $lane);
            }
            $prefix = $directory . '/' . $lane;
            if (!is_file($prefix . '.junit.xml') || !isset($result['hashes']['junit']) || self::artifactDigest($prefix . '.junit.xml') !== $result['hashes']['junit']) {
                throw new RuntimeException('Changed JUnit artifact: ' . $lane);
            }
            $identities = self::observed($prefix . '.junit.xml');
            self::equalIdentities($selected, $identities);
            array_push($observed, ...$identities);
            if (isset($result['hashes']['locks'])) {
                if (!is_file($prefix . '.locks.json') || self::artifactDigest($prefix . '.locks.json') !== $result['hashes']['locks']) {
                    throw new RuntimeException('Changed lock orders: ' . $lane);
                }
                $locks[] = self::readJson($prefix . '.locks.json');
            } elseif ($manifest['services'] ?? false) {
                $silent[] = $lane;
            }
            if ($discovery['coverage']) {
                $data = (new Unserializer())->unserialize(self::verifiedCoverage($prefix, $result));
                // A lane holds only the files it loaded; Xdebug and static analysis can classify
                // the same line differently, and the coverage merger resolves those classifications.
                $files = self::coveredFiles($data);
                if (array_any($files, static fn(string $file): bool => !isset($sources[$file]))) {
                    throw new RuntimeException('Coverage outside the source filter: ' . $lane);
                }
                if ($files !== []) {
                    $basePaths[$data['basePath']] = true;
                }
                $coverage[] = $prefix . '.cov';
            }
        }
        self::equalIdentities($expected, $assigned);
        self::equalIdentities($expected, $observed);
        self::checkLockOrders($directory, $locks, $silent, $discovery['complete'] ?? false);
        if ($discovery['coverage']) {
            $seed = $directory . '/' . self::UNCOVERED;
            $record = self::readJson($seed . '.result.json');
            if ($record['status'] !== 0 || $record['runId'] !== $discovery['runId']) {
                throw new RuntimeException('Failed or stale uncovered-file seed.');
            }
            $data = (new Unserializer())->unserialize(self::verifiedCoverage($seed, $record));
            if ($data['codeCoverage']->coveredFiles() !== []) {
                $basePaths[$data['basePath']] = true;
            }
            // The merger aligns paths by base path, so every artifact must share one.
            if (count($basePaths) > 1) {
                throw new RuntimeException('Coverage base paths differ.');
            }
            $merged = (new Merger())->merge([...$coverage, $seed . '.cov']);
            foreach ($merged['codeCoverage']->coveredFiles() as $file) {
                $merged['codeCoverage']->renameFile($file, $merged['basePath'] . '/' . $file);
            }
            $merged['basePath'] = '';
            $report = Facade::fromSerializedData($merged);
            foreach ($discovery['reports'] as $option => $target) {
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                $temporary = $target . '.tmp-' . $discovery['runId'];
                if ($option === '--coverage-text') {
                    $report->renderText($temporary);
                } else {
                    $report->renderClover($temporary);
                }
                if (!@rename($temporary, $target)) {
                    throw new RuntimeException('Could not publish coverage report: ' . $target);
                }
            }
        }
        self::writeJson($directory . '/finalize.json', ['status' => 0, 'count' => count($observed), 'files' => count($discovery['files']), 'runId' => $discovery['runId']]);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    chdir(dirname(__DIR__));
    try {
        $mode = $_SERVER['argv'][1] ?? '';
        $directory = $_SERVER['argv'][2] ?? throw new RuntimeException('Run directory is required.');
        match ($mode) {
            'discover' => BackendTestRunner::discover($directory, array_slice($_SERVER['argv'], 3)),
            'run' => BackendTestRunner::run($directory, $_SERVER['argv'][3] ?? ''),
            'merge' => BackendTestRunner::merge($directory, array_slice($_SERVER['argv'], 3)),
            'finalize' => BackendTestRunner::finalizeRun($directory),
            default => throw new RuntimeException('Expected discover, run, merge or finalize.'),
        };
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . PHP_EOL);
        exit(1);
    }
}
