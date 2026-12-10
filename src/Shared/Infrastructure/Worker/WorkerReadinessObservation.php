<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Messaging\WorkerTransportConfiguration;
use Baander\Core\EnvironmentVariable;
use Redis;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Read-only observation inside the admitted worker's private PID namespace. A worker program in a
 * process's argument vector makes it a worker process; descendants inherit BAANDER_WORKER_ROLES, so
 * the variable alone never does. The roles the variable names must be the ones the program runs,
 * and across the unit every role the layout assigns must be claimed by the worker ID it assigns.
 */
#[Exclude]
final class WorkerReadinessObservation
{
    private const array SCRIPT_ROLES = [
        'worker-scheduler.php' => [WorkerRoles::SCHEDULER],
        'worker-media.php' => [WorkerRoles::MEDIA],
        'worker-control-loops.php' => [WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA],
        'worker-native.php' => [WorkerRoles::NATIVE],
        'worker-autoscaler.php' => [WorkerRoles::AUTOSCALER],
    ];

    /** @return array<string,int> Worker ID to current generation. */
    public static function observe(string $namespace, string $bootId, int $epoch, string $unit, string $profileJson, string $appHome, string $deploymentProfileJson): array
    {
        $lease = new DeploymentLease($namespace, $bootId, $epoch);
        $profile = WorkerAutoscalingProfile::fromJson($profileJson);
        $deploymentProfile = DeploymentProfile::fromJson($deploymentProfileJson);
        $processes = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
            $pid = (int) basename(dirname($path));
            if ($pid === 1 || $pid === getmypid()) {
                continue;
            }
            $command = @file_get_contents($path);
            $status = @file_get_contents(dirname($path) . '/status');
            $environment = @file_get_contents(dirname($path) . '/environ');
            if ($command !== false && $status !== false && $environment !== false) {
                $processes[] = ['command' => explode("\0", rtrim($command, "\0")), 'status' => $status, 'environment' => $environment];
            }
        }
        $workers = self::verifyProcesses($processes, $lease, $unit, $profile, $appHome, $deploymentProfile);
        $layout = self::layout($unit, $profile, $deploymentProfile);
        $environment = [EnvironmentVariable::REDIS_URL => getenv(EnvironmentVariable::REDIS_URL), EnvironmentVariable::MESSENGER_TRANSPORT_DSN => getenv(EnvironmentVariable::MESSENGER_TRANSPORT_DSN)];
        WorkerTransportConfiguration::validate($environment, true);
        foreach ([EnvironmentVariable::REDIS_URL => 'scheduler_occurrences', EnvironmentVariable::MESSENGER_TRANSPORT_DSN => 'messages'] as $key => $stream) {
            $parts = parse_url($environment[$key]);
            if (!is_array($parts)) {
                throw new RuntimeException('Worker dependency endpoint unavailable.');
            }
            $redis = new Redis();
            $host = ($parts['scheme'] === 'rediss' ? 'tls://' : '') . $parts['host'];
            $redis->connect($host, $parts['port'] ?? 6379, 1.0, null, 0, 1.0);
            if (isset($parts['pass'])) {
                $redis->auth([rawurldecode($parts['user'] ?? 'default'), rawurldecode($parts['pass'])]);
            }
            parse_str($parts['query'] ?? '', $options);
            if (isset($options['dbindex'])) {
                $redis->select((int) $options['dbindex']);
            }
            if (!$redis->ping()) {
                throw new RuntimeException('Worker dependency unavailable.');
            }
            if ($unit === 'execution') {
                $consumers = $redis->xInfo('CONSUMERS', $stream, 'baander');
                foreach (self::carriers($layout, $stream === 'messages' ? WorkerRoles::CONSUMER : WorkerRoles::SCHEDULED_CONSUMER) as $id) {
                    $name = self::consumerName($lease, $id, $workers[$id]);
                    if (!is_array($consumers) || !in_array($name, array_column($consumers, 'name'), true)) {
                        throw new RuntimeException('Admitted worker consumer is unavailable.');
                    }
                }
            }
            $redis->close();
        }
        return $workers;
    }

    /**
     * @param list<array{command:list<string>,status:string,environment:string}> $processes
     * @return array<string,int> Worker ID to current generation.
     */
    public static function verifyProcesses(array $processes, DeploymentLease $lease, string $unit, WorkerAutoscalingProfile $profile, string $appHome, DeploymentProfile $deploymentProfile): array
    {
        $layout = self::layout($unit, $profile, $deploymentProfile);
        $generations = [];
        $claims = [];
        foreach ($processes as $process) {
            $programRoles = self::programRoles($process['command'], $appHome);
            if ($programRoles === null) {
                continue;
            }
            if (preg_match('/^PPid:\s+1$/m', $process['status']) !== 1
                || preg_match('/^State:\s+[ZXxTt]/m', $process['status']) === 1) {
                throw new RuntimeException('Worker role is not a live direct child of PID 1.');
            }
            $environment = self::environment($process['environment']);
            $id = $environment[EnvironmentVariable::BAANDER_WORKER_ID] ?? '';
            $roles = explode(',', $environment[EnvironmentVariable::BAANDER_WORKER_ROLES] ?? '');
            if (!self::sameRoles($roles, $programRoles)) {
                throw new RuntimeException('Worker launch roles differ from its program.');
            }
            $generation = $environment[EnvironmentVariable::BAANDER_WORKER_GENERATION] ?? '';
            if (preg_match('/\A[1-9][0-9]{0,8}\z/D', $generation) !== 1 || isset($generations[$id])) {
                throw new RuntimeException('Duplicate or unidentified worker generation.');
            }
            $expected = [EnvironmentVariable::BAANDER_WORKER_NAMESPACE => $lease->namespace, EnvironmentVariable::BAANDER_WORKER_BOOT_ID => $lease->bootId,
                EnvironmentVariable::BAANDER_WORKER_LEASE_EPOCH => (string) $lease->epoch, EnvironmentVariable::BAANDER_WORKER_UNIT => $unit,
                EnvironmentVariable::BAANDER_WORKER_AUTOSCALING_PROFILE => $profile->toJson(),
                EnvironmentVariable::BAANDER_DEPLOYMENT_PROFILE => $deploymentProfile->toJson()];
            if ($roles !== [WorkerRoles::NATIVE]) {
                $expected[EnvironmentVariable::MESSENGER_CONSUMER_NAME] = self::consumerName($lease, $id, (int) $generation);
            }
            foreach ($expected as $key => $value) {
                if (($environment[$key] ?? null) !== $value) {
                    throw new RuntimeException('Worker launch identity differs from admission.');
                }
            }
            $generations[$id] = (int) $generation;
            $claims[$id] = $roles;
        }
        self::verifyLayout($layout, $claims);
        return $generations;
    }

    /**
     * The worker IDs a unit runs and the roles each carries. The compact layout hosts the outbox
     * relay, scheduler and media loops in control-loops and lets the first consumer take the
     * scheduler queue as well; a fixed consumer count runs no autoscaler.
     *
     * @return array<string,list<string>>
     */
    public static function layout(string $unit, WorkerAutoscalingProfile $profile, DeploymentProfile $deploymentProfile): array
    {
        $compact = $deploymentProfile->isCompact();
        if ($unit === 'control') {
            $workers = $compact
                ? [WorkerSupervisorRunner::CONTROL_LOOPS => [WorkerRoles::RELAY, WorkerRoles::SCHEDULER, WorkerRoles::MEDIA]]
                : [WorkerRoles::RELAY => [WorkerRoles::RELAY], WorkerRoles::SCHEDULER => [WorkerRoles::SCHEDULER], WorkerRoles::MEDIA => [WorkerRoles::MEDIA]];

            return $profile->isFixed()
                ? $workers
                : $workers + [WorkerRoles::AUTOSCALER => [WorkerRoles::AUTOSCALER]];
        }
        if ($unit !== 'execution') {
            throw new RuntimeException('Unknown worker unit.');
        }
        $workers = [];
        foreach ($profile->consumerIds() as $slot => $id) {
            $workers[$id] = $compact && $slot === 0 ? [WorkerRoles::CONSUMER, WorkerRoles::SCHEDULED_CONSUMER] : [WorkerRoles::CONSUMER];
        }
        if (!$compact) {
            $workers[WorkerRoles::SCHEDULED_CONSUMER] = [WorkerRoles::SCHEDULED_CONSUMER];
        }

        return $workers + [WorkerRoles::NATIVE => [WorkerRoles::NATIVE]];
    }

    /**
     * The roles the worker program in an argument vector runs, or null when it runs none. A
     * consumer runs the roles of the queues it names; one that takes both names the scheduler
     * queue first, so due scheduled work goes before queued async work.
     *
     * @param list<string> $arguments
     * @return list<string>|null
     */
    public static function programRoles(array $arguments, string $appHome): ?array
    {
        $command = array_search('messenger:consume', $arguments, true);
        if (is_int($command)) {
            return match (self::receivers($arguments, $command)) {
                ['async'] => [WorkerRoles::CONSUMER],
                ['scheduler'] => [WorkerRoles::SCHEDULED_CONSUMER],
                ['scheduler', 'async'] => [WorkerRoles::CONSUMER, WorkerRoles::SCHEDULED_CONSUMER],
                default => throw new RuntimeException('Worker consumer names unexpected transports.'),
            };
        }
        if (in_array('app:outbox:consume', $arguments, true)) {
            return [WorkerRoles::RELAY];
        }
        foreach (self::SCRIPT_ROLES as $script => $roles) {
            if (in_array($appHome . '/bin/' . $script, $arguments, true)) {
                return $roles;
            }
        }

        return null;
    }

    /**
     * Requires the observed worker processes to claim each of the layout's roles exactly once,
     * from the worker ID the layout assigns it; the ordinary consumer role is claimed once per
     * consumer slot.
     *
     * @param array<string,list<string>> $layout
     * @param array<string,list<string>> $claims Worker ID to the roles its process claims.
     */
    public static function verifyLayout(array $layout, array $claims): void
    {
        $claimants = [];
        foreach ($claims as $roles) {
            foreach ($roles as $role) {
                $claimants[$role] = ($claimants[$role] ?? 0) + 1;
            }
        }
        unset($claimants[WorkerRoles::CONSUMER]);
        $twice = array_filter($claimants, static fn (int $count): bool => $count > 1) |> array_keys(...);
        if ($twice !== []) {
            throw new RuntimeException('Worker roles claimed twice: ' . implode(', ', $twice) . '.');
        }
        foreach ($claims as $id => $roles) {
            if (!isset($layout[$id])) {
                throw new RuntimeException('Unexpected worker process for roles ' . implode(', ', $roles) . '.');
            }
            if (!self::sameRoles($roles, $layout[$id])) {
                throw new RuntimeException(sprintf('Worker %s runs %s; the layout assigns %s.', $id, implode(', ', $roles), implode(', ', $layout[$id])));
            }
        }
        $missing = [];
        foreach (array_diff_key($layout, $claims) as $id => $roles) {
            foreach ($roles as $role) {
                $missing[] = $role === WorkerRoles::CONSUMER ? $id : $role;
            }
        }
        if ($missing !== []) {
            throw new RuntimeException('Worker process pair is incomplete; missing ' . implode(', ', $missing) . '.');
        }
    }

    /**
     * @param array<string,list<string>> $layout
     * @return list<string> The worker IDs that carry the role.
     */
    private static function carriers(array $layout, string $role): array
    {
        return array_filter($layout, static fn (array $roles): bool => in_array($role, $roles, true))
            |> array_keys(...);
    }

    /**
     * The queues a consumer command names. The console reads positional arguments on either side
     * of options, and a supervisor launch gives every option value after `=`, so every argument
     * after the command that is not an option names a queue.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function receivers(array $arguments, int $command): array
    {
        $receivers = [];
        foreach (array_slice($arguments, $command + 1) as $argument) {
            if (!str_starts_with($argument, '-')) {
                $receivers[] = $argument;
            }
        }

        return $receivers;
    }

    /** @return array<string,string> */
    private static function environment(string $raw): array
    {
        $environment = [];
        foreach (explode("\0", $raw) as $entry) {
            $pair = explode('=', $entry, 2);
            if (count($pair) === 2) {
                if (array_key_exists($pair[0], $environment)) {
                    throw new RuntimeException('Duplicate worker launch identity.');
                }
                $environment[$pair[0]] = $pair[1];
            }
        }

        return $environment;
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private static function sameRoles(array $left, array $right): bool
    {
        sort($left);
        sort($right);

        return $left === $right;
    }

    private static function consumerName(DeploymentLease $lease, string $role, int $generation): string
    {
        return 'worker-' . substr(hash('sha256', $lease->namespace), 0, 16) . '-' . $lease->bootId . '-' . $role . '-' . $generation;
    }
}
