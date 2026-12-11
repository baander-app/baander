<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Worker;

use InvalidArgumentException;

final class AutoscalingVerifier
{
    public const array THRESHOLDS = [
        'cpuMessages' => 16,
        'cpuDeadlineSeconds' => 70,
        'minimumHandlerCpuSeconds' => 16,
        'changeCooldownSeconds' => 5,
        'schedulerDeadlineSeconds' => 10,
        'messagesPerBurst' => 48,
        'handlerSeconds' => 2,
        'burstDeadlineSeconds' => 150,
        'idleDeadlineSeconds' => 110,
        'callbackDeadlineSeconds' => 570,
        'profileDeadlineSeconds' => 600,
        'maximumSampleGapSeconds' => 5,
        'mediaControlDeadlineSeconds' => 3,
        'peerMaximumAgeSeconds' => 2,
        'publicationMaximumAgeSeconds' => 3,
        'pressureBoundaryGapSeconds' => 2,
        'pressureMinimumSeconds' => 60,
        'minimumSpeedups' => ['2' => 1.15, '4' => 1.4],
    ];
    /** Every drill profile keeps this fixture's thresholds and overrides only its maximum. */
    private const string PROFILE_FIXTURE = 'tests/Fixtures/Worker/autoscaling-profile.json';
    private const array BRAKE_EVIDENCE = ['memoryRatio', 'pidsRatio', 'resourceSampleAgeSeconds', 'resourceState'];

    /** @return array<string,mixed> */
    public static function fixtureProfile(): array
    {
        return Reports::json(dirname(__DIR__, 5) . '/' . self::PROFILE_FIXTURE);
    }

    /**
     * The reason an admission state at a fixed consumer count carries when it is one the ledger's
     * severe-pressure brake defines, or null. Before the first acquire the ledger holds the count
     * with reason `fixed` and no evidence. Each acquire then records the execution unit's resource
     * sample and derives the target from it: 0 with `severe_resource_pressure` when the sample is
     * within the sample age and memory or PIDs reached its stop threshold, otherwise
     * `measurements_unavailable` when the sample is older or lacks a ratio, otherwise the count
     * with `fixed`. Without a usable sample the ledger caps the target at 1 and keeps a target the
     * brake parked at 0, so `measurements_unavailable` admits 1 or 0. The recorded evidence must
     * yield the recorded target and reason.
     *
     * @param array<string,mixed> $state
     * @param array<string,mixed> $profile the autoscaling profile's fields
     */
    public static function fixedAdmission(array $state, int $count, array $profile): ?string
    {
        $evidence = $state['evidence'] ?? null;
        if (!is_array($evidence)) {
            return null;
        }
        if ($evidence === []) {
            return [$state['target'] ?? null, $state['reason'] ?? null] === [$count, 'fixed'] ? 'fixed' : null;
        }
        $keys = array_keys($evidence);
        sort($keys);
        if ($keys !== self::BRAKE_EVIDENCE) {
            return null;
        }
        $measured = static fn(mixed $value): bool => (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0;
        [$memory, $pids, $age] = [$evidence['memoryRatio'], $evidence['pidsRatio'], $evidence['resourceSampleAgeSeconds']];
        if (!in_array($evidence['resourceState'], ['known', 'unknown', 'unavailable'], true)
            || !$measured($age) || !($memory === null || $measured($memory)) || !($pids === null || $measured($pids))) {
            return null;
        }
        $fresh = $age <= $profile['maxSampleAgeMs'] / 1000;
        $severe = ($memory !== null && $memory >= $profile['memoryStopPercent'] / 100)
            || ($pids !== null && $pids >= $profile['pidsStopPercent'] / 100);
        $defined = match (true) {
            $fresh && $severe => [[0, 'severe_resource_pressure']],
            !$fresh || $memory === null || $pids === null => [[1, 'measurements_unavailable'], [0, 'measurements_unavailable']],
            default => [[$count, 'fixed']],
        };
        $admitted = [$state['target'] ?? null, $state['reason'] ?? null];
        return in_array($admitted, $defined, true) ? $admitted[1] : null;
    }

    /**
     * Checks every sampled admission state against the brake and counts its reasons; the samples
     * where the brake engaged, with either of its own reasons, are counted and the first 32 kept.
     *
     * @param list<array<string,mixed>> $samples
     * @param array<string,mixed> $profile
     * @return array{reasons:array<string,int>,engaged:int,engagedSamples:list<array<string,mixed>>}
     */
    public static function fixedAdmissions(array $samples, int $count, array $profile): array
    {
        $reasons = [];
        $engaged = [];
        foreach ($samples as $sample) {
            $state = $sample['admission'];
            $reason = self::fixedAdmission($state, $count, $profile);
            Reports::require($reason !== null, 'A fixed consumer count admitted a target its brake does not define');
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            if ($reason !== 'fixed') {
                $engaged[] = ['unit' => $sample['unit'] ?? null, 'monotonic' => $sample['monotonic'], 'target' => $state['target'],
                    'reason' => $reason, 'evidence' => $state['evidence']];
            }
        }
        ksort($reasons);
        return ['reasons' => $reasons, 'engaged' => count($engaged), 'engagedSamples' => array_slice($engaged, 0, 32)];
    }

    /** @return list<array<string,mixed>> */
    public static function samples(string $root, string $unit = 'control', EvidenceMode $mode = EvidenceMode::Completed): array
    {
        return Reports::samples($root . '/' . $unit . '-samples.jsonl', $mode);
    }

    /** @param list<array<string,mixed>> $values
     * @return array<int,array<string,mixed>>
     */
    public static function receipts(array $values, string $batch): array
    {
        $receipts = [];
        foreach ($values as $sample) {
            foreach (Reports::records($sample['completions'] ?? '', EvidenceMode::Live) as $receipt) {
                if ($receipt['batch'] === $batch) {
                    $key = $receipt['sequence'];
                    Reports::require(
                        !isset($receipts[$key]) || $receipts[$key] == $receipt,
                        'Duplicate workload completion',
                    );
                    $receipts[$key] = $receipt;
                }
            }
        }
        return $receipts;
    }

    /**
     * @param list<array<string,mixed>>|null $values
     * @return array<string,mixed>
     */
    public static function burst(string $root, string $batch, ?array $values = null, EvidenceMode $mode = EvidenceMode::Completed): array
    {
        $publication = Reports::json($root . '/' . $batch . '.json');
        $completed = self::receipts($values ?? self::samples($root, mode: $mode), $batch);
        $expected = $batch === 'cpu' ? self::THRESHOLDS['cpuMessages'] : self::THRESHOLDS['messagesPerBurst'];
        $kind = $batch === 'cpu' ? 'cpu' : 'io';
        Reports::require(
            $publication['count'] === $expected && $publication['kind'] === $kind,
            'Workload publication differs from declared fixture',
        );
        $keys = array_keys($completed);
        sort($keys, SORT_NUMERIC);
        Reports::require(
            $keys === range(0, $expected - 1),
            $batch . ': ' . count($completed) . '/' . $expected . ' complete',
        );
        $ended = max(array_column($completed, 'finished'));
        $elapsed = $ended - $publication['started'];
        Reports::require(
            $elapsed > 0 && $elapsed <= ($kind === 'cpu' ? self::THRESHOLDS['cpuDeadlineSeconds'] : self::THRESHOLDS['burstDeadlineSeconds']),
            'Burst exceeded deadline',
        );
        Reports::require(
            array_all(
                $completed,
                static fn(array $receipt): bool => $receipt['finished'] - $receipt['started'] >= 1.9,
            ),
            'I/O wait missing',
        );
        Reports::require(
            array_all($completed, static fn(array $receipt): bool => $receipt['kind'] === $kind),
            'Wrong handler workload kind',
        );
        $cpuSeconds = array_column($completed, 'cpuSeconds')
            |> array_sum(...);
        if ($kind === 'cpu') {
            Reports::require(
                $cpuSeconds >= self::THRESHOLDS['minimumHandlerCpuSeconds'],
                'Ordinary handlers did not perform the declared CPU work',
            );
        }
        $pids = array_column($completed, 'pid')
            |> array_unique(...)
            |> array_values(...);
        sort($pids, SORT_NUMERIC);
        return [
            'batch' => $batch,
            'seconds' => $elapsed,
            'throughput' => $expected / $elapsed,
            'handlerCpuSeconds' => $cpuSeconds,
            'pids' => $pids,
            'ended' => $ended,
        ];
    }

    public static function idle(string $root, EvidenceMode $mode = EvidenceMode::Completed): void
    {
        $values = self::samples($root, mode: $mode);
        Reports::require(count($values) >= 3, 'Missing idle samples');
        foreach (array_slice($values, -3) as $sample) {
            $state = $sample['admission'];
            // An idle scaling profile returns to its minimum of one; a fixed count keeps the brake's target.
            $scales = self::runsAutoscaler($sample);
            Reports::require(
                !$state['fatal'] && ($scales ? $state['target'] === 1 : self::fixedAdmission($state, count($state['slots']), self::fixtureProfile()) !== null),
                'Invalid idle admission',
            );
            Reports::require(
                array_all(
                    $state['slots'],
                    static fn(array $slot): bool => !in_array(
                        $slot['state'],
                        [
                            'busy',
                            'completing',
                        ],
                        true,
                    ),
                ),
                'Busy slot remained at idle checkpoint',
            );
            Reports::require(
                array_all(
                    $state['slots'],
                    static fn(array $slot): bool => $slot['requestId'] === null || $slot['state'] === 'receiving',
                ),
                'Owned delivery remained at idle checkpoint',
            );
            if (!$scales) {
                // No autoscaler publishes decisions or samples the queue at a fixed consumer
                // count; verify() requires that the profile is fixed when none runs.
                continue;
            }
            $age = $sample['monotonic'] - $state['controllerAt'];
            Reports::require(
                $age >= -.25 && $age < self::THRESHOLDS['publicationMaximumAgeSeconds'],
                'Stale idle controller publication',
            );
            $evidence = $state['evidence'];
            Reports::require(
                ($evidence['queueState'] ?? null) === 'known',
                'Idle checkpoint requires known queue evidence',
            );
            $queueAge = $evidence['queueSampleAgeSeconds'] ?? null;
            Reports::require(
                (is_int($queueAge) || is_float($queueAge)) && is_finite($queueAge) && $queueAge >= 0,
                'Invalid idle queue age',
            );
            Reports::require(
                max(0, $age) + $queueAge < self::THRESHOLDS['publicationMaximumAgeSeconds'],
                'Idle checkpoint queue evidence was stale',
            );
            Reports::require(
                array_all(
                    ['unreadCount', 'pendingCount', 'dueCount'],
                    static fn(string $key): bool => ($evidence[$key] ?? null) === 0,
                ),
                'Queue work remained at idle checkpoint',
            );
        }
    }

    /** @param list<array<string,mixed>> $values
     * @return list<array<string,mixed>>
     */
    public static function streamWindow(array $values, float $start, float $end, string $name): array
    {
        Reports::require(count($values) > 20, 'Insufficient ' . $name . ' samples');
        $gaps = [];
        foreach (array_slice($values, 1) as $index => $sample) {
            $gaps[] = $sample['monotonic'] - $values[$index]['monotonic'];
        }
        Reports::require(
            $gaps !== [] && min($gaps) > 0 && max($gaps) <= self::THRESHOLDS['maximumSampleGapSeconds'],
            $name . ' sampling stalled or reversed',
        );
        $window = Reports::window($values, $start, $end);
        Reports::require(count($window) > 1, 'Missing ' . $name . ' pressure window');
        Reports::require(
            $window[0]['monotonic'] - $start <= 2 && $end - $window[array_key_last($window)]['monotonic'] <= 2,
            'Truncated ' . $name . ' pressure window',
        );
        return $window;
    }

    /**
     * Without an autoscaler, at a fixed consumer count, the ledger keeps its first controller
     * publication and the status reports no controller age.
     *
     * @param array<string,mixed> $sample
     * @param array<string,mixed> $identity
     */
    public static function currentAuthority(array $sample, array $identity, bool $scales = true): string
    {
        $now = $sample['monotonic'];
        $state = $sample['admission'];
        Reports::require(Reports::identity($state, $identity), 'Foreign ledger authority');
        Reports::require(
            !$scales || ($now - $state['controllerAt'] >= -.25 && $now - $state['controllerAt'] < 3),
            'Stale controller publication',
        );
        foreach (['control', 'execution'] as $unit) {
            $peer = $sample[$unit];
            Reports::require($peer !== [] && Reports::identity($peer, $identity), 'Foreign peer authority');
            Reports::require(
                $peer['unit'] === $unit && $peer['ready'] === true && $peer['draining'] === false,
                'Peer unavailable',
            );
            Reports::require(
                $now - $peer['time'] >= -.25 && $now - $peer['time'] < 2,
                'Peer heartbeat exceeded continuity deadline',
            );
        }
        $resource = $sample['resource'];
        Reports::require(
            $resource !== [] && Reports::identity($resource, $identity),
            'Foreign resource authority',
        );
        $observation = $resource['observation'];
        Reports::require(
            $now - $observation['sampledAt'] >= -.25 && $now - $observation['sampledAt'] < 3,
            'Stale resource publication',
        );
        Reports::require(
            in_array($observation['state'], ['known', 'unknown', 'unavailable'], true),
            'Invalid resource state',
        );
        if ($observation['state'] === 'known') {
            Reports::require(
                array_all(
                    ['cpuUtilization', 'memoryRatio', 'pidsRatio'],
                    static fn(string $key): bool => (is_int($observation[$key] ?? null) || is_float($observation[$key] ?? null))
                        && is_finite($observation[$key])
                        && $observation[$key] >= 0,
                ),
                'Known resource publication lacks pressure measurements',
            );
        }
        $status = $sample['status'];
        Reports::require(
            $status !== [] && $status['state'] === 'known' && $status['authorityValid'] === true && $status['controllerFresh'] === true,
            'Unavailable status authority/controller',
        );
        Reports::require(
            $scales ? ($status['controllerAgeSeconds'] >= 0 && $status['controllerAgeSeconds'] < 3) : $status['controllerAgeSeconds'] === null,
            'Status controller age exceeded deadline',
        );
        Reports::require(
            $status['resourceFresh'] === ($status['resources']['state'] === 'known'),
            'Resource status freshness contradicts its state',
        );
        // At a fixed count a stale sample is the brake's measurements_unavailable case, which
        // verify() checks against the brake's own definition.
        foreach ($scales ? ['queue', 'resource'] : [] as $component) {
            if (($state['evidence'][$component . 'State'] ?? null) === 'known') {
                $age = $state['evidence'][$component . 'SampleAgeSeconds'];
                Reports::require($age >= 0 && $age < 3, 'Known decision measurement was stale');
            }
        }
        return $observation['state'];
    }

    /** @param array<string,mixed> $sample
     * @return list<array{array<string,mixed>,list<string>}>
     */
    public static function nativeProcesses(array $sample): array
    {
        $result = [];
        foreach ($sample['processes'] as $process) {
            $arguments = explode("\0", rtrim($process['cmdline'] ?? '', "\0"));
            if (array_any($arguments, static fn(string $argument): bool => basename($argument) === 'ffmpeg')) {
                Reports::require(
                    $process['pid'] > 0 && ctype_digit((string) $process['startTicks']),
                    'Missing native PID identity',
                );
                $result[] = [$process, $arguments];
            }
        }
        return $result;
    }

    /** @param list<array<string,mixed>> $containers
     * @param list<array<string,mixed>> $values
     * @param list<array<string,mixed>> $execution
     * @return array<string,mixed>
     */
    public static function startupMetrics(array $containers, array $values, array $execution): array
    {
        $result = [];
        foreach (['control' => [$containers[0], $values], 'execution' => [$containers[1], $execution]] as $unit => [
            $container,
            $source,
        ]) {
            $first = $source[0];
            $started = (float) (new \DateTimeImmutable($container['State']['StartedAt']))->format('U.u');
            $created = (float) (new \DateTimeImmutable($container['Created']))->format('U.u');
            $result[$unit] = [
                'createdToStartedSeconds' => $started - $created,
                'startedToCheckpointSeconds' => $first['wallTime'] - $started,
                'firstCheckpointMemoryBytes' => Reports::integer($first['memory.current']),
                'firstCheckpointPids' => Reports::integer($first['pids.current']),
                'residentProcessCount' => count($first['processes']),
                'residentRssBytes' => array_column($first['processes'], 'rssBytes')
                    |> array_sum(...),
            ];
            Reports::require(
                $result[$unit]['startedToCheckpointSeconds'] >= 0,
                'First checkpoint predates startup',
            );
        }
        $result['databaseConnectionsAtFirstCheckpoint'] = $values[0]['connections'];
        $result['scope'] = 'Container startup through first qualification sample includes application readiness, '
            . 'harness checks and the observation-gap probe; dependency/media preparation is outside this interval. '
            . 'First checkpoint process/RSS counts include the qualification observer.';
        return $result;
    }

    /**
     * The qualification's profile fixture fixes the minimum consumer count at one and varies the
     * maximum; equal counts run no autoscaler.
     *
     * @return array<string,mixed>
     */
    public static function verify(string $root, int $maximum, int $minimum = 1): array
    {
        $scales = self::scales($minimum, $maximum);
        $values = self::samples($root);
        Reports::require(count($values) > 20, 'Insufficient control samples');
        Reports::require(
            array_all($values, static fn(array $sample): bool => self::runsAutoscaler($sample) === $scales),
            $scales ? 'A control sample lacks the autoscaler' : 'An autoscaler ran at a fixed consumer count',
        );
        $first = $values[0]['lease'];
        Reports::require(
            array_all(
                $values,
                static fn(array $sample): bool => $sample['lease']['owner_boot_id'] === $first['owner_boot_id']
                    && $sample['lease']['epoch'] === $first['epoch']
                    && $sample['lease']['state'] === 'active'
                    && Reports::truth($sample['lease']['unexpired']),
            ),
            'Lease continuity failed',
        );
        $identity = array_intersect_key($values[0]['admission'], array_flip(['namespace', 'bootId', 'epoch']));
        Reports::require(
            $first['owner_boot_id'] === $identity['bootId'] && $first['epoch'] === $identity['epoch'],
            'Lease and publication authority differ',
        );
        $resourceStates = ['known' => 0, 'unknown' => 0, 'unavailable' => 0];
        foreach ($values as $sample) {
            ++$resourceStates[self::currentAuthority($sample, $identity, $scales)];
            $state = $sample['admission'];
            Reports::require(
                $state !== [] && !$state['fatal'] && count($state['slots']) === $maximum,
                'Invalid resident slot capacity',
            );
            $occupied = count(array_filter(
                $state['slots'],
                static fn(array $slot): bool => $slot['requestId'] !== null,
            ));
            Reports::require(
                $state['target'] >= 0 && $state['target'] <= $maximum && $occupied <= $maximum,
                'Resident occupancy exceeded',
            );
            Reports::require(
                !empty($sample['control']) && !empty($sample['execution']) && !empty($sample['resource']) && !empty($sample['status']),
                'Peer/resource/status evidence missing',
            );
        }
        $bursts = [];
        foreach (['cold', 'repeat'] as $name) {
            $result = self::burst($root, $name, $values);
            $start = Reports::json($root . '/' . $name . '.json')['started'];
            $phase = Reports::window($values, $start, $result['ended']);
            Reports::require(
                $phase !== [] && array_column(array_column($phase, 'admission'), 'target') |> max(...) === $maximum,
                'I/O burst did not reach admitted maximum',
            );
            Reports::require(
                !$scales || array_any(
                    $phase,
                    static fn(array $sample): bool => ($sample['admission']['evidence']['durationSeconds'] ?? null) !== null,
                ),
                'Duration evidence missing',
            );
            $bursts[] = $result;
        }
        $media = Reports::json($root . '/media.json')['evidence'];
        Reports::require(
            count(array_unique($media['videoJobs'])) === $media['slots']['video'] && $media['audioBytes'] >= 8192,
            'Missing admitted media work',
        );
        Reports::require(
            $media['desiredStateSamples'] !== [] && max(array_column(
                $media['desiredStateSamples'],
                'seconds',
            )) <= 3,
            'Media control exceeded deadline',
        );
        $cpuBurst = self::burst($root, 'cpu', $values);
        $pressureStart = $media['pressureStartedAt'];
        $pressureEnd = $media['pressureEndedAt'];
        Reports::require($pressureEnd - $pressureStart >= 60, 'Pressure window lasted less than sixty seconds');
        self::streamWindow($values, $pressureStart, $pressureEnd, 'control');
        // The execution unit has no CPU quota, so media load is measured against every host CPU and
        // rarely crosses the CPU ceiling; the policy tests cover blocked growth. The drill requires
        // host-relative measurement under media load, and that admission never grows on high CPU evidence.
        $pressure = Reports::window($values, $pressureStart + 5, $pressureEnd);
        Reports::require($pressure !== [], 'Missing control samples under media CPU load');
        $high = static fn(array $sample): bool => ($sample['admission']['evidence']['cpuUtilization'] ?? 0) >= .85
            || ($sample['admission']['evidence']['cpuThrottledRatio'] ?? 0) >= .1;
        foreach (array_slice($pressure, 1) as $index => $after) {
            Reports::require(
                !$high($after) || $after['admission']['target'] <= $pressure[$index]['admission']['target'],
                'Admission grew during measured CPU pressure',
            );
        }
        $transitions = [];
        foreach (array_slice($values, 1) as $index => $after) {
            $before = $values[$index];
            Reports::require(
                $after['monotonic'] - $before['monotonic'] <= self::THRESHOLDS['maximumSampleGapSeconds'],
                'Control sampling stalled',
            );
            if ($before['admission']['target'] !== $after['admission']['target']) {
                $transitions[] = [
                    'monotonic' => $after['monotonic'],
                    'controllerAt' => $after['admission']['controllerAt'],
                    'before' => $before['admission']['target'],
                    'after' => $after['admission']['target'],
                    'reason' => $after['admission']['reason'],
                ];
            }
        }
        // Only an autoscaler's decisions observe a cooldown; at a fixed count every change is the brake's.
        $normal = array_filter(
            $scales ? $transitions : [],
            static fn(array $change): bool => $change['before'] > 0 && $change['after'] > 0 && !in_array(
                $change['reason'],
                [
                    'measurements_unavailable',
                    'authority_unavailable',
                    'severe_resource_pressure',
                ],
                true,
            ),
        )
            |> array_values(...);
        foreach (array_slice($normal, 1) as $index => $after) {
            Reports::require(
                $after['controllerAt'] - $normal[$index]['controllerAt'] >= self::THRESHOLDS['changeCooldownSeconds'] - .5,
                'Target changes violated cooldown',
            );
        }
        self::idle($root);
        $execution = self::samples($root, 'execution');
        Reports::require(
            $execution !== [] && array_all(
                $execution,
                static fn(array $sample): bool => !empty($sample['memory.current'])
                    && !empty($sample['pids.current'])
                    && !empty($sample['cpu.stat'])
                    && !empty($sample['processes']),
            ),
            'Missing execution measurements',
        );
        $executionWindow = self::streamWindow($execution, $pressureStart, $pressureEnd, 'execution');
        $hostRelative = self::hostRelative($pressure, Reports::window($execution, $pressureStart + 5, $pressureEnd));
        $units = Reports::json($root . '/containers-before.json');
        $unitResources = KillOrderEvidence::unlimitedPair($units[0], $units[1]);
        foreach ($execution as $sample) {
            self::currentAuthority($sample, $identity, $scales);
        }
        $brake = $scales ? null : self::fixedAdmissions([...$values, ...$execution], $maximum, self::fixtureProfile());
        $cpuStart = Reports::json($root . '/cpu.json')['started'];
        $cpuControl = Reports::window($values, $cpuStart, $cpuBurst['ended']);
        $cpuExecution = Reports::window($execution, $cpuStart, $cpuBurst['ended']);
        Reports::require(count($cpuControl) > 2 && count($cpuExecution) > 2, 'Missing ordinary CPU observations');
        $cpuUsage = (
            Reports::counters($cpuExecution[array_key_last($cpuExecution)]['cpu.stat'])['usage_usec']
            - Reports::counters($cpuExecution[0]['cpu.stat'])['usage_usec']
        ) / 1e6;
        Reports::require($cpuUsage >= 16, 'Execution cgroup did not account ordinary CPU pressure');
        $cpuPressure = array_filter(
            $cpuControl,
            static fn(array $sample): bool => ($sample['admission']['evidence']['cpuUtilization'] ?? null) !== null,
        )
            |> array_values(...);
        $utilizations = array_column($cpuPressure, 'admission')
            |> (static fn(array $states): array => array_column($states, 'evidence'))
            |> (static fn(array $evidence): array => array_column($evidence, 'cpuUtilization'));
        Reports::require(
            !$scales || ($cpuPressure !== [] && max($utilizations) > 0),
            'Ordinary CPU utilization evidence missing',
        );
        $cpuTargets = array_column($cpuControl, 'admission')
            |> (static fn(array $states): array => array_column($states, 'target'));
        foreach (array_slice($cpuControl, 1) as $index => $after) {
            Reports::require(
                !$high($after) || $after['admission']['target'] <= $cpuControl[$index]['admission']['target'],
                'Ordinary admission grew on high CPU decision evidence',
            );
        }
        $cpuBurst += [
            'executionCpuSeconds' => $cpuUsage,
            'peakUtilization' => $utilizations === [] ? null : max($utilizations),
            'minimumTarget' => min($cpuTargets),
            'maximumTarget' => max($cpuTargets),
            'transitions' => Reports::window($transitions, $cpuStart, $cpuBurst['ended']),
        ];
        $backlog = $media['ordinaryBacklog'];
        Reports::require(
            count($backlog) > 1 && min(array_column($backlog, 'receiverDepth')) > 0,
            'Ordinary media backlog disappeared',
        );
        $backlogEnd = $backlog[array_key_last($backlog)];
        Reports::require(
            $backlogEnd['acknowledged'] > $backlog[0]['acknowledged'],
            'Ordinary consumer made no acknowledged media progress',
        );
        Reports::require(
            $backlogEnd['relayedEvents'] > $backlog[0]['relayedEvents'],
            'Outbox relay made no media progress',
        );
        for ($offset = 0; $offset < 50; $offset += 10) {
            $window = array_filter(
                $backlog,
                static fn(array $row): bool => $pressureStart + $offset <= $row['monotonic'] && $row['monotonic'] < $pressureStart + $offset + 10,
            )
                |> array_values(...);
            Reports::require(
                count($window) > 1 && $window[array_key_last($window)]['acknowledged'] > $window[0]['acknowledged'],
                'Ordinary consumer stalled for ten seconds under media pressure',
            );
        }
        $occurrences = $media['dueOccurrences'];
        Reports::require(count($occurrences) >= 4, 'Missing due scheduler pressure probes');
        $completionTimes = [];
        foreach ($occurrences as $occurrence) {
            $returned = $occurrence['execution'];
            Reports::require(
                !empty($returned) && Reports::truth($returned['returned']),
                'Due scheduler occurrence did not return',
            );
            Reports::require(
                $returned['deployment_namespace'] === $identity['namespace']
                    && $returned['deployment_boot_id'] === $identity['bootId']
                    && Reports::integer($returned['deployment_epoch']) === $identity['epoch'],
                'Scheduler occurrence used foreign deployment authority',
            );
            $duration = Reports::number($returned['completion_seconds']);
            Reports::require(
                $duration >= 0 && $duration <= self::THRESHOLDS['schedulerDeadlineSeconds'],
                'Due scheduler occurrence exceeded completion deadline',
            );
            $completionTimes[] = $duration;
        }
        $nativeCounts = [];
        $prioritized = 0;
        $audioIdentities = null;
        foreach ($executionWindow as $sample) {
            $native = self::nativeProcesses($sample);
            foreach ($native as [$process, $arguments]) {
                if (!KillOrderEvidence::nativeCommand($arguments)) {
                    continue;
                }
                Reports::require(
                    ($process['nice'] ?? null) === KillOrderEvidence::NATIVE_COMMAND_NICENESS
                        && ($process['oomScoreAdj'] ?? null) === KillOrderEvidence::MEDIA_WORK,
                    'Native command did not run at nice 10 with the media work out-of-memory score',
                );
                ++$prioritized;
            }
            $videos = array_filter(
                $native,
                static fn(array $entry): bool => in_array(
                    '/media/source/video.mkv',
                    $entry[1],
                    true,
                ),
            );
            $audio = array_filter(
                $native,
                static fn(array $entry): bool => in_array(
                    '/media/source/track.flac',
                    $entry[1],
                    true,
                ),
            );
            Reports::require(
                count($videos) >= $media['slots']['video'] && count($audio) >= $media['slots']['audio'],
                'Every video and audio native slot did not stay occupied',
            );
            $identities = [];
            foreach ($audio as [$process]) {
                $identities[$process['pid'] . ':' . $process['startTicks']] = [
                    $process['pid'],
                    (string) $process['startTicks'],
                ];
            }
            $audioIdentities = $audioIdentities === null ? $identities : array_intersect_key(
                $audioIdentities,
                $identities,
            );
            $nativeCounts[] = count($native);
        }
        Reports::require(!empty($audioIdentities), 'Admitted held audio PID identity changed during pressure');
        Reports::require($prioritized > 0, 'No running native command was sampled under media CPU load');
        $heldAudio = array_values($audioIdentities);
        sort($heldAudio);
        foreach ([$values, $execution] as $source) {
            Reports::require(
                $source[0]['monotonic'] <= $values[0]['monotonic'] + 2 && $source[array_key_last($source)]['monotonic'] >= $values[array_key_last($values)]['monotonic'] - 2,
                'Truncated complete observation interval',
            );
        }
        $heartbeat = Reports::timings(array_map(
            static fn(array $sample): float => $sample['monotonic'] - $sample['control']['time'],
            $values,
        ));
        $cpuSeconds = (Reports::counters($execution[array_key_last($execution)]['cpu.stat'])['usage_usec'] - Reports::counters($execution[0]['cpu.stat'])['usage_usec']) / 1e6;
        $gap = self::gapReceipt($root);
        Reports::require(($gap['controller'] !== null) === $scales, 'Observation gap receipt does not match the consumer count');
        $result = [
            'maximum' => $maximum,
            'minimum' => $minimum,
            'autoscaler' => $scales,
            'fixedAdmission' => $brake,
            'bursts' => $bursts,
            'ordinaryCpu' => $cpuBurst,
            'mediaOrdinaryProgress' => [
                'minimumReceiverDepth' => min(array_column($backlog, 'receiverDepth')),
                'acknowledged' => $backlogEnd['acknowledged'] - $backlog[0]['acknowledged'],
                'relayedEvents' => $backlogEnd['relayedEvents'] - $backlog[0]['relayedEvents'],
            ],
            'mediaScheduler' => [
                'returned' => count($occurrences),
                'completion' => Reports::timings($completionTimes),
            ],
            'samples' => count($values),
            'transitions' => $transitions,
            'peakMemoryBytes' => max(array_map(
                static fn(array $sample): int => Reports::integer($sample['memory.current']),
                $execution,
            )),
            'peakPids' => max(array_map(
                static fn(array $sample): int => Reports::integer($sample['pids.current']),
                $execution,
            )),
            'peakDatabaseConnections' => max(array_column($values, 'connections')),
            'thresholds' => self::THRESHOLDS,
            'heartbeat' => $heartbeat,
            'mediaControl' => Reports::timings(array_column($media['desiredStateSamples'], 'seconds')),
            'resourceStates' => $resourceStates,
            'observationGap' => $gap,
            'startup' => self::startupMetrics(
                Reports::json($root . '/containers-before.json'),
                $values,
                $execution,
            ),
            'executionCpuSeconds' => $cpuSeconds,
            'nativePressure' => [
                'samples' => count($executionWindow),
                'minimumProcesses' => min($nativeCounts),
                'heldAudioIdentities' => $heldAudio,
                'prioritizedCommandSamples' => $prioritized,
            ],
            'hostRelativeMeasurement' => $hostRelative,
            'unitResources' => $unitResources,
            'cpuPressure' => KillOrderEvidence::pressureProcesses(Reports::samples($root . '/pressure.log')),
            'peakResidentRssBytes' => max(array_map(
                static fn(array $sample): int|float => array_column(
                    $sample['processes'],
                    'rssBytes',
                )
                    |> array_sum(...),
                $execution,
            )),
            'coverageLimits' => [
                'The cold artifact labels the first 48-message burst after harness work and the observation-gap probe. '
                    . 'Duration EWMA is already initialized; pristine cold-start performance is not measured. '
                    . 'Pure policy tests cover absent duration history.',
                'Blocking wait models I/O, not an external provider latency distribution.',
                'Retry race coverage comes from the separate real Messenger integration suite.',
            ],
        ];
        Reports::publish($root . '/qualification.json', $result);
        return $result;
    }

    /**
     * Worker units carry no CPU, memory or PID limit, so the execution cgroup is measured against
     * the host: every known observation carries the host's CPU count and memory, the cgroup's task
     * bound, and a utilization that matches the cgroup's own CPU time over all host CPUs.
     *
     * @param list<array<string,mixed>> $control
     * @param list<array<string,mixed>> $execution
     * @return array{hostCpus:int,taskBound:int,observations:int,meanUtilization:float,cgroupUtilization:float}
     */
    public static function hostRelative(array $control, array $execution): array
    {
        Reports::require(count($execution) > 1, 'Missing execution samples for host-relative measurement');
        $host = $execution[0]['host'] ?? null;
        Reports::require(
            is_array($host) && is_int($host['cpus'] ?? null) && $host['cpus'] > 0
                && is_int($host['memoryBytes'] ?? null) && is_int($host['tasks'] ?? null),
            'Execution sampler lacks the host figures',
        );
        foreach ($execution as $sample) {
            Reports::require(
                str_starts_with(trim((string) $sample['cpu.max']), 'max ') && trim((string) $sample['memory.max']) === 'max',
                'Execution cgroup carries a CPU or memory limit',
            );
        }
        $tasks = self::taskBound($execution, $host['tasks']);
        $utilizations = [];
        foreach ($control as $sample) {
            $observation = $sample['resource']['observation'];
            if ($observation['state'] !== 'known') {
                continue;
            }
            Reports::require(
                (float) ($observation['cpuQuotaCores'] ?? 0) === (float) $host['cpus']
                    && ($observation['memoryMax'] ?? null) === $host['memoryBytes'] && ($observation['pidsMax'] ?? null) === $tasks,
                'Resource observation is not measured against the host',
            );
            $utilizations[(string) $observation['sampledAt']] = Reports::number($observation['cpuUtilization']);
        }
        Reports::require($utilizations !== [], 'No known resource observation under media CPU load');
        $observed = array_sum($utilizations) / count($utilizations);
        $first = $execution[0];
        $last = $execution[array_key_last($execution)];
        $measured = (Reports::counters($last['cpu.stat'])['usage_usec'] - Reports::counters($first['cpu.stat'])['usage_usec'])
            / 1e6 / (($last['monotonic'] - $first['monotonic']) * $host['cpus']);
        // A quota- or single-CPU-relative figure would differ from the host-relative one by the host's CPU count.
        Reports::require(
            $measured > 0 && $observed >= $measured / 2 && $observed <= $measured * 2,
            'Measured CPU utilization is not relative to the host CPUs',
        );
        return [
            'hostCpus' => $host['cpus'],
            'taskBound' => $tasks,
            'observations' => count($utilizations),
            'meanUtilization' => round($observed, 4),
            'cgroupUtilization' => round($measured, 4),
        ];
    }

    /**
     * The execution cgroup's task bound: the host's when pids.max reads `max`. The unit sets no PID
     * limit, which KillOrderEvidence::unlimitedPair checks in its container configuration, but a
     * systemd cgroup driver gives every container scope the manager's DefaultTasksMax, so pids.max
     * may instead hold that one host-wide value for the whole run.
     *
     * @param list<array<string,mixed>> $execution
     */
    private static function taskBound(array $execution, int $hostTasks): int
    {
        $bounds = array_map(static fn(array $sample): string => trim((string) $sample['pids.max']), $execution)
            |> array_unique(...);
        Reports::require(count($bounds) === 1, 'Execution cgroup task bound changed during the run');
        $bound = $bounds[array_key_first($bounds)];
        if ($bound === 'max') {
            return $hostTasks;
        }
        Reports::require(
            preg_match('/\A[1-9][0-9]*\z/D', $bound) === 1 && (int) $bound <= $hostTasks,
            'Execution cgroup task bound is not a host-wide value',
        );
        return (int) $bound;
    }

    /** @return array<string,mixed> */
    public static function gapReceipt(string $root): array
    {
        $receipt = Reports::json($root . '/gap.json');
        $identity = array_intersect_key($receipt, array_flip(['namespace', 'bootId', 'epoch']));
        if ($receipt['controller'] === null) {
            return self::fixedGapReceipt($receipt, $identity);
        }
        $controller = $receipt['controller'];
        Reports::require(
            $controller['pid'] > 0 && ctype_digit((string) $controller['startTicks']),
            'Missing controller PID identity',
        );
        Reports::require(
            $controller['role'] === 'autoscaler' && $controller['generation'] === 1,
            'Unexpected controller role',
        );
        Reports::require(
            $receipt['finishedAt'] - $receipt['startedAt'] > 0 && $receipt['finishedAt'] - $receipt['startedAt'] <= 25,
            'Observation gap exceeded bounded deadline',
        );
        Reports::require(
            $receipt['publishedAt'] - $receipt['stoppedAt'] >= $receipt['maxSampleAgeSeconds'] + .19,
            'Message published before controller became stale',
        );
        Reports::require(
            $receipt['staleAt'] - $receipt['publishedAt'] >= 1.19,
            'Insufficient unread hold observation',
        );
        Reports::require(
            $receipt['staleAt'] <= $receipt['resumedAt'] && $receipt['resumedAt'] < $receipt['recoveredAt'],
            'Invalid pause/recovery chronology',
        );
        Reports::require(
            $receipt['recoveredAt'] - $receipt['resumedAt'] <= 12,
            'Observation recovery exceeded twelve seconds',
        );
        $stale = $receipt['staleStatus'];
        Reports::require(
            $stale['state'] === 'unavailable' && $stale['controllerFresh'] === false && $stale['authorityValid'] === true,
            'Invalid stale controller status',
        );
        Reports::require(
            $stale['controllerAgeSeconds'] >= $receipt['maxSampleAgeSeconds'],
            'Unavailability did not represent controller staleness',
        );
        $recovered = $receipt['recoveredStatus'];
        Reports::require(
            $recovered['state'] === 'known' && $recovered['controllerFresh'] === true && $recovered['authorityValid'] === true,
            'Missing recovered controller status',
        );
        Reports::require(
            $recovered['controllerAgeSeconds'] >= 0 && $recovered['controllerAgeSeconds'] < $receipt['maxSampleAgeSeconds'],
            'Recovered controller remains stale',
        );
        $proof = $receipt['unreadProof'];
        Reports::require(
            $proof['present'] === 1 && $proof['pending'] === 0 && $proof['unread'] === 1,
            'Work consumed during stale controller admission',
        );
        $redisId = static fn(string $value): array => array_map(intval(...), explode('-', $value));
        Reports::require(
            $redisId($proof['lastDeliveredId']) < $redisId($receipt['messageId']),
            'Stale controller advanced Redis delivery identity',
        );
        foreach (['staleHealth', 'recoveredHealth'] as $name) {
            self::gapHealth($receipt[$name], $identity);
        }
        $completion = $receipt['completion'];
        Reports::require(
            $completion['batch'] === 'observation-gap' && $completion['sequence'] === 0,
            'Unexpected observation-gap completion',
        );
        Reports::require(
            $receipt['resumedAt'] <= $completion['started'] && $completion['started'] < $completion['finished'] && $completion['finished'] <= $receipt['recoveredAt'] + .25,
            'Gap completion preceded recovery',
        );
        Reports::require($completion['finished'] - $completion['started'] >= 1.9, 'Gap workload wait missing');
        return [
            'seconds' => $receipt['finishedAt'] - $receipt['startedAt'],
            'staleControllerAgeSeconds' => $stale['controllerAgeSeconds'],
            'recoverySeconds' => $receipt['recoveredAt'] - $receipt['resumedAt'],
            'controller' => $controller,
            'messageId' => $receipt['messageId'],
            'unreadWhileStale' => true,
            'completedAfterRecovery' => true,
        ];
    }

    /**
     * A fixed consumer count runs no autoscaler: its gap receipt shows the message admitted after
     * the ledger's only controller publication, its initialization, had aged past the freshness
     * limit that parks a scaling profile's requests.
     *
     * @param array<string,mixed> $receipt
     * @param array<string,mixed> $identity
     * @return array<string,mixed>
     */
    private static function fixedGapReceipt(array $receipt, array $identity): array
    {
        $controllerAge = $receipt['publishedAt'] - $receipt['controllerAt'];
        Reports::require(
            $controllerAge >= $receipt['maxSampleAgeSeconds'] + .19,
            'Message published before the controller publication aged past its freshness limit',
        );
        $reasons = [];
        foreach (['status', 'admittedStatus'] as $name) {
            $status = $receipt[$name];
            Reports::require(
                $status['state'] === 'known' && $status['authorityValid'] === true && $status['controllerFresh'] === true
                    && $status['controllerAgeSeconds'] === null,
                'A fixed consumer count reported its admission status as unavailable',
            );
            $admission = ['target' => $status['desired'] ?? null, 'reason' => $status['reason'] ?? null, 'evidence' => $status['evidence'] ?? null];
            $reasons[$name] = self::fixedAdmission($admission, $receipt['maximum'], self::fixtureProfile());
            Reports::require($reasons[$name] !== null, 'A fixed consumer count reported a target its brake does not define');
        }
        self::gapHealth($receipt['health'], $identity);
        $completion = $receipt['completion'];
        Reports::require(
            $completion['batch'] === 'observation-gap' && $completion['sequence'] === 0,
            'Unexpected observation-gap completion',
        );
        Reports::require(
            $receipt['publishedAt'] <= $completion['started'] && $completion['started'] < $completion['finished']
                && $completion['finished'] <= $receipt['admittedAt'] + .25,
            'Gap completion preceded its publication',
        );
        Reports::require($completion['finished'] - $completion['started'] >= 1.9, 'Gap workload wait missing');
        Reports::require(
            $receipt['admittedAt'] - $receipt['publishedAt'] <= 12,
            'Fixed-count admission exceeded twelve seconds',
        );
        Reports::require(
            $receipt['finishedAt'] - $receipt['startedAt'] > 0 && $receipt['finishedAt'] - $receipt['startedAt'] <= 25,
            'Observation gap exceeded bounded deadline',
        );
        return [
            'seconds' => $receipt['finishedAt'] - $receipt['startedAt'],
            'controller' => null,
            'controllerAgeAtPublicationSeconds' => $controllerAge,
            'admissionSeconds' => $receipt['admittedAt'] - $receipt['publishedAt'],
            'admissionReasons' => $reasons,
            'messageId' => $receipt['messageId'],
            'completedWithoutController' => true,
        ];
    }

    /**
     * @param array<string,mixed> $health
     * @param array<string,mixed> $identity
     */
    private static function gapHealth(array $health, array $identity): void
    {
        $authority = $health['lease'];
        Reports::require(
            $authority['owner_boot_id'] === $identity['bootId'] && Reports::integer($authority['epoch']) === $identity['epoch'],
            'Foreign gap lease authority',
        );
        Reports::require(
            $authority['state'] === 'active' && Reports::truth($authority['unexpired']),
            'Gap lease inactive',
        );
        foreach (['control', 'execution'] as $unit) {
            $peer = $health['peers'][$unit];
            Reports::require(Reports::identity($peer, $identity), 'Foreign gap peer authority');
            Reports::require(
                $peer['unit'] === $unit && $peer['ready'] === true && $peer['draining'] === false,
                'Gap peer unavailable',
            );
            Reports::require(
                $health['sampledAt'] - $peer['time'] >= -.25 && $health['sampledAt'] - $peer['time'] < 2,
                'Observation gap disturbed peer freshness',
            );
        }
    }

    /** Whether an autoscaler runs: equal minimum and maximum consumer counts leave nothing to scale. */
    public static function scales(int $minimum, int $maximum): bool
    {
        return $minimum < $maximum;
    }

    /** @param array<string,mixed> $sample */
    private static function runsAutoscaler(array $sample): bool
    {
        return array_any(
            $sample['processes'] ?? [],
            static fn(array $process): bool => array_any(
                explode("\0", (string) ($process['cmdline'] ?? '')),
                static fn(string $argument): bool => basename($argument) === 'worker-autoscaler.php',
            ),
        );
    }

    public static function compare(string $root): void
    {
        $results = [];
        foreach ([1, 2, 4] as $maximum) {
            $results[$maximum] = Reports::json($root . '/' . $maximum . '/qualification.json');
        }
        $speedups = [];
        foreach ([2, 4] as $maximum) {
            $speedups[$maximum] = [];
            foreach ($results[1]['bursts'] as $index => $base) {
                if (isset($results[$maximum]['bursts'][$index])) {
                    $speedups[$maximum][] = $base['seconds'] / $results[$maximum]['bursts'][$index]['seconds'];
                }
            }
            Reports::require(
                $speedups[$maximum] !== [] && min($speedups[$maximum]) >= self::THRESHOLDS['minimumSpeedups'][$maximum],
                'Insufficient measured speedup',
            );
        }
        Reports::publish($root . '/comparison.json', ['speedups' => $speedups, 'thresholds' => self::THRESHOLDS]);
    }

    /** @param list<string> $arguments */
    public static function main(array $arguments): int
    {
        $mode = $arguments[0] ?? throw new InvalidArgumentException('Supply autoscaling verification mode');
        if ($mode === 'thresholds') {
            echo json_encode(self::THRESHOLDS, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
            return 0;
        }
        $root = $arguments[1] ?? throw new InvalidArgumentException('Supply evidence directory');
        $result = match ($mode) {
            'burst' => self::burst($root, $arguments[2] ?? throw new InvalidArgumentException('Supply batch'), mode: EvidenceMode::Live),
            'idle' => self::idle($root, EvidenceMode::Live),
            'verify' => self::verify(
                $root,
                Reports::integer($arguments[2] ?? throw new InvalidArgumentException('Supply maximum')),
                isset($arguments[3]) ? Reports::integer($arguments[3]) : 1,
            ),
            'gap' => self::gapReceipt($root),
            'compare' => self::compare($root),
            default => throw new InvalidArgumentException('Unknown autoscaling mode: ' . $mode),
        };
        if ($mode === 'verify') {
            echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
        }
        return 0;
    }
}
