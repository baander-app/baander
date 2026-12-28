<?php

declare(strict_types=1);

namespace Baander\DevCi\Backend;

use Baander\Configuration\ApplicationLayout;
use Baander\Configuration\ToolingConfiguration;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class Coordinator
{
    private const string SHARD_DIRECTORY = '/tmp/baander-shards';

    public static function positiveInteger(string $value, string $name, ?int $maximum = null): int
    {
        if (preg_match('/^[1-9][0-9]*$/D', $value) !== 1 || filter_var($value, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException($name . ' must be a positive integer');
        }
        $integer = (int) $value;
        if ($maximum !== null && $integer > $maximum) {
            throw new InvalidArgumentException($name . ' must be between 1 and ' . $maximum);
        }
        return $integer;
    }

    /** @param list<string> $files
     * @param array<string,string> $native
     * @param array<string,float|int> $weights seconds by test file relative to the application root; they order the stack lanes only
     * @param bool $worthwhile whether the files get only as many stack lanes as their weights are worth
     * @return array<string,array{files:list<string>,processes:int,batch:int,services:bool,privileged:bool}>
     */
    public static function partition(array $files, array $native, int $workers, ?string $applicationRoot = null, array $weights = [], bool $worthwhile = false): array
    {
        if ($files === [] || count(array_unique($files)) !== count($files)) {
            throw new InvalidArgumentException('Discovery must contain unique, nonempty test files');
        }
        $applicationRoot ??= ApplicationLayout::load()->root;
        $ordinary = $serial = $services = [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $relative = str_starts_with($file, $applicationRoot . '/') ? substr($file, strlen($applicationRoot) + 1) : $file;
            if (isset($native[$relative])) {
                $serial[] = $file;
            } elseif (str_starts_with($relative, 'tests/Functional/') || str_starts_with($relative, 'tests/Integration/')) {
                $services[$file] = $relative;
            } else {
                $ordinary[] = $file;
            }
        }
        $lanes = [];
        if ($ordinary !== []) {
            $lanes['ordinary'] = [
                'files' => $ordinary,
                'processes' => min($workers, count($ordinary)),
                'batch' => 25,
                'services' => false,
                'privileged' => false,
            ];
        }
        if ($serial !== []) {
            $lanes['native'] = [
                'files' => $serial,
                'processes' => 1,
                'batch' => 1,
                'services' => false,
                'privileged' => true,
            ];
        }
        $stacks = min($workers, count($services));
        if ($worthwhile) {
            $seconds = array_sum(self::milliseconds($services, $weights)) / 1000;
            $stacks = min($stacks, Workers::lanesFor($seconds, $workers));
        }
        foreach (self::balance($services, $stacks, $weights) as $index => $selected) {
            $lanes['stack-' . ($index + 1)] = [
                'files' => $selected,
                'processes' => 1,
                'batch' => 1,
                'services' => true,
                'privileged' => true,
            ];
        }
        return $lanes;
    }

    /**
     * Longest processing time first: each file, heaviest first, joins the lane with the least
     * weight so far. Equal weights keep path order, and equal loads take the lowest lane, so
     * without any weights the files are dealt round-robin in path order.
     *
     * @param array<string,string> $files relative paths by file, in path order
     * @param array<string,float|int> $weights
     * @return list<list<string>> the files of each lane, in path order
     */
    private static function balance(array $files, int $count, array $weights): array
    {
        $weightOf = self::milliseconds($files, $weights);
        $order = array_keys($files);
        usort($order, static fn(string $a, string $b): int => ($weightOf[$b] <=> $weightOf[$a]) ?: strcmp($a, $b));
        $lanes = array_fill(0, $count, []);
        $loads = array_fill(0, $count, 0);
        foreach ($order as $file) {
            $lane = array_search(min($loads), $loads, true);
            $lanes[$lane][] = $file;
            $loads[$lane] += $weightOf[$file];
        }
        return array_map(static function (array $lane): array {
            sort($lane, SORT_STRING);
            return $lane;
        }, $lanes);
    }

    /**
     * Each file's weight in whole milliseconds, at least one, so that sums do not depend on
     * floating-point order. A file without a weight counts the median weight.
     *
     * @param array<string,string> $files relative paths by file
     * @param array<string,float|int> $weights
     * @return array<string,int>
     */
    private static function milliseconds(array $files, array $weights): array
    {
        $known = array_map(static fn(float|int $seconds): int => max(1, (int) round($seconds * 1000)), $weights);
        $default = self::median(array_values($known));
        return array_map(static fn(string $relative): int => $known[$relative] ?? $default, $files);
    }

    /** @param list<int> $values */
    private static function median(array $values): int
    {
        if ($values === []) {
            return 1;
        }
        sort($values);
        $middle = intdiv(count($values), 2);
        return count($values) % 2 === 1 ? $values[$middle] : intdiv($values[$middle - 1] + $values[$middle], 2);
    }

    /**
     * The lanes BAANDER_TEST_LANES selects, comma-separated, or null for every lane. A name must
     * be a lane that a run with this many workers can have.
     *
     * @return list<string>|null
     */
    private static function laneSelection(string $value, int $workers): ?array
    {
        $selection = explode(',', $value)
            |> (static fn(array $names): array => array_map(trim(...), $names))
            |> array_filter(...)
            |> array_unique(...)
            |> array_values(...);
        $lanes = ['ordinary', 'native', ...array_map(static fn(int $index): string => 'stack-' . $index, range(1, $workers))];
        $unknown = array_diff($selection, $lanes);
        if ($unknown !== []) {
            throw new InvalidArgumentException('BAANDER_TEST_LANES names unknown lanes: ' . implode(', ', $unknown) . '; with ' . $workers . ' workers the lanes are ' . implode(', ', $lanes));
        }
        return $selection === [] ? null : $selection;
    }

    /**
     * Whether these PHPUnit arguments leave out no test: they only shape the reports or the order.
     *
     * @param list<string> $arguments
     */
    private static function selectsEveryTest(array $arguments): bool
    {
        foreach ($arguments as $index => $argument) {
            if (!str_starts_with($argument, '--coverage-') && !str_starts_with($argument, '--random-order-seed') && !str_starts_with($argument, '--random-seed')
                && !(in_array($arguments[$index - 1] ?? '', ['--random-order-seed', '--random-seed'], true) && ctype_digit($argument))) {
                return false;
            }
        }
        return true;
    }

    private static function runId(string $value): ?string
    {
        if ($value !== '' && preg_match('/^[0-9a-f]{32}$/D', $value) !== 1) {
            throw new InvalidArgumentException('BAANDER_TEST_RUN_ID must be 32 lowercase hexadecimal digits');
        }
        return $value === '' ? null : $value;
    }

    /** @param array<string,string> $environment */
    private static function artifactDirectory(string $root, array $environment): string
    {
        $artifacts = $environment['BAANDER_TEST_ARTIFACTS'] ?? $root . '/var/test-runs';
        if (!str_starts_with($artifacts, '/')) {
            $artifacts = getcwd() . '/' . $artifacts;
        }
        $artifacts .= '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        if (!mkdir($artifacts, 0700, true)) {
            throw new RuntimeException('Cannot create backend artifacts directory');
        }
        printf("Backend artifacts: %s\n", $artifacts);
        return $artifacts;
    }

    /** @param list<string> $arguments
     * @param array<string,string>|null $environment
     */
    public static function main(array $arguments, string $root, ?array $environment = null): int
    {
        $environment ??= getenv();
        $workers = isset($environment['BAANDER_TEST_PROCESSES'])
            ? self::positiveInteger($environment['BAANDER_TEST_PROCESSES'], 'BAANDER_TEST_PROCESSES', Workers::MOST)
            : null;
        $disable = $environment['BAANDER_TEST_DISABLE_SWOOLE'] ?? '0';
        if (!in_array($disable, ['0', '1'], true)) {
            throw new InvalidArgumentException('BAANDER_TEST_DISABLE_SWOOLE must be 0 or 1');
        }
        $selection = self::laneSelection($environment['BAANDER_TEST_LANES'] ?? '', $workers ?? Workers::FEWEST);
        $runId = self::runId($environment['BAANDER_TEST_RUN_ID'] ?? '');
        // The shards of one run have to agree on the count, whichever machine each of them is on.
        if ($selection !== null || $runId !== null) {
            $workers ??= Workers::FEWEST;
        }
        $configuration = ToolingConfiguration::forRepository($root, $environment);
        $timeout = $configuration->budgets->seconds('backend');
        ApplicationLayout::load($root . '/packages/baander-configuration/resources/application-layout.json');
        $turn = $selection === null && self::selectsEveryTest($arguments)
            ? HostTurn::take($environment['BAANDER_TEST_HOST_DIRECTORY'] ?? '/tmp/baander-host-' . fileowner('/proc/self'), $root, static function (string $line): void {
                print $line . "\n";
            })
            : null;
        $artifacts = self::artifactDirectory($root, $environment);
        $started = Runtime::now();
        $runtime = new Runtime($artifacts, $timeout, $root, $environment, $configuration);
        $pending = [];
        $ran = [];
        $status = 1;
        try {
            $runtime->connect();
            $worthwhile = $workers === null;
            $workers ??= Workers::forHost(...$runtime->hostSize());
            $runtime->prepareArchive();
            $discovery = $runtime->createApp('discovery');
            $runtime->helper($discovery, ['discover', Runtime::RUN_DIRECTORY, ...($runId === null ? [] : ['--run-id=' . $runId]), '--colors=never',
                '--display-all-issues', '--fail-on-phpunit-notice', '--fail-on-skipped', ...$arguments], $artifacts . '/discovery.log');
            $run = $artifacts . '/run';
            mkdir($run, 0700);
            $runtime->docker(['cp', $discovery . ':' . Runtime::RUN_DIRECTORY . '/.', $run]);
            $selected = json_decode(file_get_contents($run . '/discovery.json'), true, flags: JSON_THROW_ON_ERROR);
            $native = json_decode(file_get_contents($root . '/scripts/backend-native-tests.json'), true, flags: JSON_THROW_ON_ERROR);
            $lanes = self::partition(array_keys($selected['files']), $native, $workers, $runtime->layout->root, TestWeights::read($root), $worthwhile);
            // A shard writes every manifest, so the merge can check that all shards agree on them.
            foreach ($lanes as $lane => $spec) {
                file_put_contents($run . '/' . $lane . '.json', json_encode($spec, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
            }
            $testCount = $selected['files']
                |> (static fn(array $files): array => array_map(count(...), $files))
                |> array_sum(...);
            printf(
                "Selected %d tests in %d files; %d lanes, %d workers\n",
                $testCount,
                count($selected['files']),
                count($lanes),
                $workers,
            );
            $chosen = $selection === null ? $lanes : array_intersect_key($lanes, array_flip($selection));
            $ran = array_keys($chosen);
            if ($selection !== null) {
                printf(
                    "Lane selection: %s (lanes of this run: %s); seed %d; run id %s\n",
                    implode(', ', $selection),
                    implode(', ', array_keys($lanes)),
                    $selected['seed'],
                    $selected['runId'],
                );
            }
            // A lane joins $pending as soon as it starts, so the finally block can cancel it if a
            // later start fails.
            $start = static function (array $lanes) use ($runtime, $run, $selected, &$pending): void {
                foreach ($lanes as $lane => $spec) {
                    $pending[] = $runtime->startLane($lane, $spec, $run, $selected['coverage']);
                }
            };
            $databases = array_filter($chosen, static fn(array $spec): bool => $spec['services']);
            // The native lane runs one test after the other and is the longest where it does not
            // wait for the ordinary lane, so it starts first there. The database lanes run beside
            // the others. One worker, the diagnostic setting, stays sequential.
            $beside = match (true) {
                $workers >= Workers::NATIVE_BESIDE_ORDINARY => array_diff_key($chosen, ['ordinary' => true]),
                $workers > 1 => $databases,
                default => [],
            };
            uasort($beside, static fn(array $one, array $other): int => $one['services'] <=> $other['services']);
            $start($beside);
            $statuses = [];
            foreach (array_diff_key($chosen, $beside, $databases) as $lane => $spec) {
                $statuses[] = $runtime->finishLane($runtime->startLane($lane, $spec, $run, $selected['coverage']));
            }
            $start(array_diff_key($databases, $beside));
            while ($pending !== []) {
                $lane = array_shift($pending);
                $statuses[] = $runtime->finishLane($lane);
            }
            if ($selection === null) {
                $runtime->docker(['cp', $run . '/.', $discovery . ':' . Runtime::RUN_DIRECTORY]);
                self::finalize($runtime, $discovery, $artifacts, $selected, $root, $statuses);
            } elseif (array_any($statuses, self::failed(...))) {
                throw new RuntimeException('Backend shard failed; inspect lane logs', array_find($statuses, self::failed(...)));
            }
            $status = 0;
        } catch (Throwable $error) {
            $status = self::exitStatus($error);
            fwrite(STDERR, $error->getMessage() . "\n");
        } finally {
            foreach ($pending as $lane) {
                $lane['process']->cancel();
                try {
                    $runtime->finishLane($lane);
                } catch (Throwable $error) {
                    fwrite(STDERR, $error->getMessage() . "\n");
                }
            }
            $status = self::cleanup($runtime, $status);
            $turn?->release();
            $elapsed = Runtime::now() - $started;
            file_put_contents($artifacts . '/timing.json', json_encode(['status' => $status, 'elapsed' => $elapsed, 'workers' => $workers, 'image' => $runtime->image, 'lanes' => $ran], JSON_THROW_ON_ERROR) . "\n");
            printf("Backend exit %d; elapsed %.1fs; artifacts %s\n", $status, $elapsed, $artifacts);
        }
        return $status;
    }

    /**
     * Finalizes the run directory already in the container, retains it, and publishes the
     * coverage reports.
     *
     * @param array<string,mixed> $discovery
     * @param list<int> $statuses the exit statuses of the lanes
     */
    private static function finalize(Runtime $runtime, string $app, string $artifacts, array $discovery, string $root, array $statuses): void
    {
        $run = $artifacts . '/run';
        $result = $runtime->helper($app, ['finalize', Runtime::RUN_DIRECTORY], $artifacts . '/finalize.log', false);
        $runtime->docker(['cp', $app . ':' . Runtime::RUN_DIRECTORY . '/.', $run]);
        if ($result->exitCode !== 0 || array_any($statuses, self::failed(...))) {
            throw new RuntimeException('Backend validation failed; inspect lane and finalize logs', $result->exitCode !== 0 ? $result->exitCode : array_find($statuses, self::failed(...)));
        }
        foreach ($discovery['reports'] ?? [] as $option => $target) {
            $destination = str_starts_with($target, '/') ? $target : $root . '/' . $target;
            if (!is_dir(dirname($destination))) {
                mkdir(dirname($destination), 0700, true);
            }
            $staging = $destination . '.' . $runtime->prefix;
            try {
                $runtime->docker(['cp', $app . ':' . (str_starts_with($target, '/') ? $target : $runtime->layout->root . '/' . $target), $staging]);
                if (!is_dir($artifacts . '/reports')) {
                    mkdir($artifacts . '/reports', 0700);
                }
                if (!copy($staging, $artifacts . '/reports/' . ($option === '--coverage-text' ? 'report.txt' : 'clover.xml')) || !rename($staging, $destination)) {
                    throw new RuntimeException('Cannot publish backend report: ' . $destination);
                }
            } finally {
                if (is_file($staging)) {
                    unlink($staging);
                }
            }
        }
    }

    private static function failed(int $status): bool
    {
        return $status !== 0;
    }

    private static function exitStatus(Throwable $error): int
    {
        return $error->getCode() > 0 && $error->getCode() <= 255 ? $error->getCode() : 1;
    }

    private static function cleanup(Runtime $runtime, int $status): int
    {
        try {
            if (!$runtime->cleanup()) {
                $status = $status ?: 1;
            }
        } catch (Throwable $error) {
            $status = $status ?: 1;
            fwrite(STDERR, 'Cleanup failed: ' . $error->getMessage() . "\n");
        }
        $runtime->close();
        return $status;
    }

    /**
     * Joins shards, separate runs of one discovery that each ran some of its lanes, into one run
     * and finalizes it in a fresh container of the shards' image. Every shard must have passed on
     * that image; the backend runner's merge checks that the shards' discoveries and manifests
     * agree and that each lane ran in exactly one shard. The merged artifact directory has a
     * single run's shape. Its timing records each shard and, as the run's elapsed time, the
     * slowest shard's.
     *
     * @param list<string> $arguments the shards' artifact directories
     */
    public static function merge(array $arguments, string $root): int
    {
        $environment = getenv();
        if ($arguments === []) {
            throw new InvalidArgumentException('Usage: merge-backend-shards.php SHARD_ARTIFACTS...');
        }
        $shards = array_map(self::shard(...), $arguments);
        $images = array_column($shards, 'image') |> array_unique(...) |> array_values(...);
        if (count($images) !== 1) {
            throw new RuntimeException('Shards ran on different images: ' . implode(', ', $images));
        }
        $configuration = ToolingConfiguration::forRepository($root, $environment);
        ApplicationLayout::load($root . '/packages/baander-configuration/resources/application-layout.json');
        $artifacts = self::artifactDirectory($root, $environment);
        $runtime = new Runtime($artifacts, $configuration->budgets->seconds('backend'), $root, $environment, $configuration);
        $status = 1;
        try {
            $runtime->connect();
            if ($runtime->image !== $images[0]) {
                throw new RuntimeException('The merge image ' . $runtime->image . " is not the shards' image " . $images[0]);
            }
            $runtime->prepareArchive();
            $app = $runtime->createApp('merge');
            $paths = [];
            foreach ($shards as $index => $shard) {
                self::stageShard($shard['directory'] . '/run', $artifacts . '/shards/' . ($index + 1));
                $paths[] = self::SHARD_DIRECTORY . '/' . ($index + 1);
            }
            $runtime->docker(['cp', $artifacts . '/shards/.', $app . ':' . self::SHARD_DIRECTORY]);
            $runtime->docker(['exec', $app, 'chown', '-R', 'www-data:www-data', self::SHARD_DIRECTORY]);
            $runtime->helper($app, ['merge', Runtime::RUN_DIRECTORY, ...$paths], $artifacts . '/merge.log');
            mkdir($artifacts . '/run', 0700);
            $discovery = json_decode(file_get_contents($shards[0]['directory'] . '/run/discovery.json'), true, flags: JSON_THROW_ON_ERROR);
            self::finalize($runtime, $app, $artifacts, $discovery, $root, []);
            $status = 0;
        } catch (Throwable $error) {
            $status = self::exitStatus($error);
            fwrite(STDERR, $error->getMessage() . "\n");
        } finally {
            $status = self::cleanup($runtime, $status);
            $elapsed = max(array_column($shards, 'elapsed'));
            file_put_contents($artifacts . '/timing.json', json_encode([
                'status' => $status,
                'elapsed' => $elapsed,
                'workers' => max(array_column($shards, 'workers')),
                'image' => $images[0],
                'lanes' => array_merge(...array_column($shards, 'lanes')),
                'shards' => array_map(static fn(array $shard): array => [
                    'artifacts' => $shard['directory'],
                    'status' => $shard['status'],
                    'elapsed' => $shard['elapsed'],
                    'lanes' => $shard['lanes'],
                ], $shards),
            ], JSON_THROW_ON_ERROR) . "\n");
            printf("Backend merge exit %d; slowest shard %.1fs; artifacts %s\n", $status, $elapsed, $artifacts);
        }
        return $status;
    }

    /** @return array{directory:string,status:int,elapsed:float,workers:int,image:string,lanes:list<string>} */
    private static function shard(string $directory): array
    {
        $contents = @file_get_contents($directory . '/timing.json');
        $timing = $contents === false ? null : json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($timing) || !is_int($timing['status'] ?? null) || !is_numeric($timing['elapsed'] ?? null)
            || !is_int($timing['workers'] ?? null) || !is_string($timing['image'] ?? null) || !is_array($timing['lanes'] ?? null)) {
            throw new RuntimeException('Not a backend shard: ' . $directory);
        }
        if ($timing['status'] !== 0) {
            throw new RuntimeException('Shard did not pass: ' . $directory . ' (status ' . $timing['status'] . ')');
        }
        return [
            'directory' => $directory,
            'status' => $timing['status'],
            'elapsed' => (float) $timing['elapsed'],
            'workers' => $timing['workers'],
            'image' => $timing['image'],
            'lanes' => array_values(array_filter($timing['lanes'], is_string(...))),
        ];
    }

    private static function stageShard(string $run, string $staged): void
    {
        mkdir($staged, 0700, true);
        foreach (glob($run . '/*') ?: [] as $path) {
            if (is_file($path) && !copy($path, $staged . '/' . basename($path))) {
                throw new RuntimeException('Cannot stage shard artifact: ' . $path);
            }
        }
    }
}
