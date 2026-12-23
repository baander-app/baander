<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Infrastructure\LogViewer\ArchiveReader;
use App\Shared\Infrastructure\LogViewer\FileRecordReader;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use App\Shared\Infrastructure\LogViewer\LogNormalizer;
use App\Shared\Infrastructure\LogViewer\LogStorageLimitException;

final class Collector
{
    /** A path that has not changed for this long is quiet: it is looked at on the slower cadence. */
    private const int QUIET_AFTER_SECONDS = 600;

    private ?DockerClient $docker;
    /** @var array<string,DockerLogSession> */
    private array $dockerSessions = [];
    /** @var array<string,array<string,mixed>> */
    private array $dockerProgress = [];
    /** @var array<string,array{signature:string,generation:string,members:list<string>,checkedAt:float}> */
    private array $archiveObservations = [];
    /** @var array<string,array{signature:string,members:list<string>}> */
    private array $archiveMemberCache = [];
    /** @var array<string,array{directories:array<string,array{names:list<string>,mtime:int,listedAt:int,look:float}>,entries:list<array{path:string,archive:bool}>,complete:bool}> */
    private array $fileInventories = [];
    /** @var array<string,float> when each file of the inventories is due for its next look */
    private array $fileLooks = [];
    /** Cached Docker inspect payloads; any lifecycle event for the id or the TTL invalidates them. */
    private float $inspectionTtl = 300.0;
    /** @var array<string,array{payload:array<string,mixed>,checkedAt:float}> */
    private array $containerInspections = [];
    /** Daemon identity re-verified on this cadence; a failed check is never cached. */
    private float $daemonVerificationTtl = 60.0;
    private ?float $daemonVerifiedAt = null;
    /** @var array<string,bool> the id set the event stream maintains between authoritative lists */
    private array $containerIds = [];
    private bool $containersListed = false;
    /** @var array<string,string> the generation of each stopped container whose log was read to its end */
    private array $drainedContainers = [];
    private float $listRefreshAt = 0.0;
    /** One followed event stream across cycles; null while a broken connection awaits reopening. */
    private ?\Generator $eventsChunks = null;
    private string $eventsBuffer = '';
    /** True while the stream sits at a chunk this run already consumed; the next drain resumes past it. */
    private bool $eventsRead = false;
    /** Sources are rewritten when their payload changes; the heartbeat row alone refreshes its timestamps on this cadence. */
    private float $sourceTimestampTtl;
    /** @var array<string,float> */
    private array $sourceWrites = [];
    private ?string $finalService = null;
    private readonly \Closure $archiveHasher;
    /** @var array<string,array<string,mixed>> */
    private array $sourceStates = [];
    private bool $originsRestored = false;
    private int $eventsSince;
    /** @var array<string,array{signature:string,since:float,read:bool}> read is set once the checkpoint reached the end of the file this signature describes */
    private array $fileObservations = [];
    private bool $final = false;
    private float $finalDeadline = 0;
    private bool $fileFailure = false;
    /** The time-based retention sweep needs no per-cycle cadence; the byte budget check below stays per cycle. */
    private float $retentionSweepAt = 0.0;
    /** Set by a sweep and kept until the spill it started has emptied enough of the in-memory tier. */
    private bool $spillDue = false;
    /** @var array<string,bool> */
    private array $connectedSources = [];

    public function __construct(private readonly AgentConfiguration $config, private readonly LogIndex $index, ?\Closure $archiveHasher = null, float $heartbeatSeconds = 30.0, private readonly float $sweepSeconds = 60.0, private readonly float $quietLookSeconds = 10.0)
    {
        $this->archiveHasher = $archiveHasher ?? static fn (string $path): string => hash_file('xxh128', $path);
        $this->sourceTimestampTtl = max(0.0, $heartbeatSeconds);
        $this->docker = $config->get('dockerSocket') ? new DockerClient($config->get('dockerSocket')) : null;
        $this->eventsSince = time() - 60;
        foreach ($index->sourceItems() as $source) {
            if ($source['id'] === LogIndex::sourceId($config->get('nodeId').':docker')) {
                $this->eventsSince = $source['eventCursor'] ?? $this->eventsSince;
            }
        }
    }

    public function tick(?string $finalContainer = null, ?float $deadline = null): void
    {
        $this->sourceStates = $this->index->sourceRows();
        $this->refreshFileAvailability();
        $this->final = null !== $finalContainer;
        $this->finalDeadline = $deadline ?? microtime(true) + 5;
        $this->fileFailure = false;
        $this->finalService = null;
        if (!$this->final) {
            $this->collect(null);
            $this->maintainStorage();

            return;
        }
        $this->index->pastMemoryBudget(function () use ($finalContainer): void {
            $this->collect($finalContainer);
        });
        // A retiring container's collection answers by its own outcome. Storage maintenance waits
        // for the next regular cycle: neither its failure nor a sweep that outlasts the deadline
        // decides whether the final collection completed.
        if ($this->fileFailure) {
            throw new \RuntimeException('Final file collection incomplete.');
        }
    }

    /**
     * Each step runs whether or not an earlier one threw, so the tier's spill runs once the disk
     * has room, whatever failed before it.
     * A single failure, or several alike, is rethrown as it is; distinct failures are named
     * together, so the cycle reports each of them.
     */
    private function maintainStorage(): void
    {
        $steps = [];
        if (microtime(true) >= $this->retentionSweepAt) {
            $this->retentionSweepAt = microtime(true) + $this->sweepSeconds;
            $before = gmdate('c', time() - $this->config->get('retentionDays', 7) * 86400);
            $steps[] = fn (): int => $this->index->prune($before);
            $steps[] = fn () => $this->index->forgetSources($this->goneSources(), $before);
            $this->spillDue = true;
        }
        if ($this->spillDue) {
            // One block per cycle: a retiring container's final collection runs between two of them.
            $steps[] = function (): void {
                $this->spillDue = $this->index->compact(1);
            };
        }
        $steps[] = fn (): int => $this->index->pruneToSize($this->index->maxStorageBytes());
        $failures = [];
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $error) {
                $failures[] = $error;
            }
        }
        if ([] === $failures) {
            return;
        }
        $distinct = array_map(static fn (\Throwable $failure): string => $failure::class.': '.$failure->getMessage(), $failures)
            |> array_unique(...);
        if (1 === count($distinct)) {
            throw $failures[0];
        }
        $message = 'Storage maintenance failed: '.implode('; ', $distinct);
        // A storage limit stays one, so callers keep treating it as backpressure.
        throw array_all($failures, static fn (\Throwable $failure): bool => $failure instanceof LogStorageLimitException)
            ? new LogStorageLimitException($message, 0, $failures[0])
            : new \RuntimeException($message, 0, $failures[0]);
    }

    private function collect(?string $finalContainer): void
    {
        if (null !== $this->docker) {
            $this->containers($finalContainer);
        }
        foreach ($this->config->get('fileRoots', []) as $root) {
            if ($this->final && null !== $this->finalService && $root['service'] !== $this->finalService) {
                continue;
            }
            $this->files($root);
        }
    }

    /** Rows from an agent that did not store a source's origin or availability yet gain both, once per process. */
    private function restoreSourceOrigins(): void
    {
        $prefix = $this->config->get('nodeId').':file:';
        foreach ($this->sourceStates as $id => $source) {
            if ('file' === ($source['kind'] ?? null) && !isset($source['originPath']) && str_starts_with($source['name'], $prefix)) {
                $path = substr($source['name'], strlen($prefix));
                foreach ($this->config->get('fileRoots', []) as $root) {
                    if (str_starts_with($path, rtrim($root['path'], '/').'/')) {
                        $source['originPath'] = $path;
                        $source['originRoot'] = $root['path'];
                        break;
                    }
                }
            }
            if (!array_key_exists('available', $source) || 'collector' === ($source['kind'] ?? null) && str_contains($source['name'], ':checkpoint:')) {
                $source['available'] = false;
            }
            $this->sourceStates[$id] = $source;
            $this->index->upsertSource($source);
        }
        if (array_any($this->sourceStates, static fn (array $source): bool => 'archive' === ($source['kind'] ?? null) && !isset($source['originPath']))) {
            $this->restoreArchiveOrigins();
        }
    }

    private function restoreArchiveOrigins(): void
    {
        foreach ($this->config->get('fileRoots', []) as $root) {
            if (realpath($root['path']) !== $root['path'] || !is_dir($root['path'])) {
                continue;
            }
            try {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root['path'], \FilesystemIterator::SKIP_DOTS));
                $scanned = 0;
                foreach ($files as $file) {
                    if (++$scanned > 10000) {
                        break;
                    }
                    $path = $file->getPathname();
                    if (!preg_match('/\.(gz|zip)$/iD', $path) || !$this->readableOrigin($path, $root['path'])) {
                        continue;
                    }
                    try {
                        $members = $this->archiveMembers($path);
                    } catch (\Throwable) {
                        continue;
                    }
                    foreach ($members as $member) {
                        $id = LogIndex::sourceId($this->config->get('nodeId').':file:'.$path.':member:'.$member);
                        if (isset($this->sourceStates[$id])) {
                            $this->sourceStates[$id] = array_replace($this->sourceStates[$id], ['originPath' => $path, 'originRoot' => $root['path']]);
                            $this->index->upsertSource($this->sourceStates[$id]);
                        }
                    }
                }
            } catch (\UnexpectedValueException) {
                continue;
            }
        }
    }

    /**
     * Availability is refreshed before a Docker backlog can hold the cycle. The first cycle checks
     * every origin; later ones only the files due for a look. A file that left its inventory stays
     * unavailable until a listing brings it back.
     */
    private function refreshFileAvailability(): void
    {
        $firstCycle = !$this->originsRestored;
        if ($firstCycle) {
            $this->restoreSourceOrigins();
            $this->originsRestored = true;
        }
        $now = microtime(true);
        $membersByPath = [];
        foreach ($this->sourceStates as $id => $source) {
            if (!isset($source['originPath'], $source['originRoot'])) {
                continue;
            }
            $look = $this->fileLooks[$source['originPath']] ?? null;
            if (!$firstCycle && (null === $look ? !($source['available'] ?? false) : $now < $look)) {
                continue;
            }
            $available = $this->readableOrigin($source['originPath'], $source['originRoot']);
            if ($available && 'archive' === ($source['kind'] ?? null)) {
                try {
                    $membersByPath[$source['originPath']] ??= $this->archiveMembers($source['originPath']);
                    $available = in_array($source['member'] ?? '', $membersByPath[$source['originPath']], true);
                } catch (\Throwable) {
                    $available = false;
                }
            }
            if ('archive' === ($source['originError'] ?? null)) {
                $available = false;
            }
            if (($source['available'] ?? null) !== $available) {
                $source['available'] = $available;
                $this->index->upsertSource($source);
                $this->sourceStates[$id] = $source;
            }
        }
    }

    /**
     * Sources that cannot come back: the daemon no longer lists the container, or a complete
     * inventory of the root no longer holds the file. An unreachable daemon or root names none.
     * @return list<string>
     */
    private function goneSources(): array
    {
        $gone = [];
        foreach ($this->sourceStates as $id => $source) {
            $container = $source['container'] ?? (preg_match('/:checkpoint:([a-f0-9]{12,64})$/D', $source['name'], $match) ? $match[1] : null);
            if (null !== $container ? $this->containersListed && !isset($this->containerIds[$container]) : isset($source['originPath']) && ($this->fileInventories[$source['originRoot']]['complete'] ?? false) && !isset($this->fileLooks[$source['originPath']])) {
                $gone[] = (string) $id;
            }
        }

        return $gone;
    }

    /** When a path is due again: in the next cycle after a recent change, on the slow cadence once it is quiet. */
    private function nextLook(int $mtime, float $now): float
    {
        return $now - $mtime > self::QUIET_AFTER_SECONDS ? $now + $this->quietLookSeconds : 0.0;
    }

    /** Member names keyed by the archive's inode/size/mtime/ctime signature, so an unchanged archive is not re-parsed every cycle.
     * @return list<string>
     */
    private function archiveMembers(string $path): array
    {
        clearstatcache(true, $path);
        $signature = fileinode($path).':'.filesize($path).':'.filemtime($path).':'.filectime($path);
        $cached = $this->archiveMemberCache[$path] ?? null;
        if (null !== $cached && $cached['signature'] === $signature) {
            return $cached['members'];
        }
        $members = (new ArchiveReader())->members($path);
        $this->archiveMemberCache[$path] = ['signature' => $signature, 'members' => $members];

        return $members;
    }

    private function readableOrigin(string $path, string $root): bool
    {
        if (!in_array($root, array_column($this->config->get('fileRoots', []), 'path'), true) || !str_starts_with($path, rtrim($root, '/').'/') || realpath($root) !== $root || realpath($path) !== $path || is_link($path) || !is_file($path)) {
            return false;
        }
        // A fresh access() check, not a cached one, stands in for opening the file every cycle.
        clearstatcache(true, $path);

        return is_readable($path);
    }

    /**
     * Drains the followed event stream into the id set and the inspect cache. Re-delivered events
     * after a broken connection are harmless: inspect invalidation and id admission are idempotent.
     * @return array<string,array<string,mixed>> admitted event attributes by container id, this cycle
     */
    private function drainEvents(): array
    {
        $admitted = [];
        if (null === $this->eventsChunks) {
            $this->eventsBuffer = '';
            $this->eventsChunks = $this->docker->chunks('/events?'.http_build_query(['since' => $this->eventsSince, 'filters' => json_encode(['type' => ['container']])]), 0.05);
            $this->eventsChunks->rewind();
            $this->eventsRead = false;
        }
        $advanced = $this->eventsRead;
        $bytes = 0;
        while ($this->eventsChunks->valid()) {
            if ($advanced) {
                $this->eventsChunks->next();
                if (!$this->eventsChunks->valid()) {
                    break;
                }
            }
            $advanced = true;
            $this->eventsRead = true;
            $chunk = $this->eventsChunks->current();
            if ('' === $chunk) {
                break;
            }
            $bytes += strlen($chunk);
            $this->eventsBuffer .= $chunk;
            while (false !== ($newline = strpos($this->eventsBuffer, "\n"))) {
                $line = substr($this->eventsBuffer, 0, $newline);
                $this->eventsBuffer = substr($this->eventsBuffer, $newline + 1);
                $event = json_decode($line, true);
                if (!is_array($event) || !isset($event['Actor']['ID'])) {
                    continue;
                }
                // A restart changes the log generation, so any lifecycle event retires the cached inspect.
                unset($this->containerInspections[$event['Actor']['ID']]);
                $this->eventsSince = max($this->eventsSince, (int) ($event['time'] ?? 0));
                if ($this->config->admits(['Id' => $event['Actor']['ID'], 'Labels' => $event['Actor']['Attributes'] ?? []])) {
                    $this->containerIds[$event['Actor']['ID']] = true;
                    $admitted[$event['Actor']['ID']] = $event['Actor']['Attributes'];
                }
            }
            if ($bytes >= 2097152) {
                break;
            }
        }
        if (!$this->eventsChunks->valid()) {
            // The daemon closed the stream; the next cycle re-opens it from the last event time.
            // Log streams that ended with it may have been cut short, so they are opened once more.
            $this->eventsChunks = null;
            $this->drainedContainers = [];
        }

        return $admitted;
    }

    private function containers(?string $finalContainer): void
    {
        $node = $this->config->get('nodeId');
        $daemonSource = LogIndex::sourceId($node.':docker');
        try {
            if (null === $this->daemonVerifiedAt || microtime(true) - $this->daemonVerifiedAt >= $this->daemonVerificationTtl) {
                $info = $this->docker->json('/info');
                if (($info['ID'] ?? '') !== $this->config->get('expectedDaemonId')) {
                    throw new \RuntimeException('Docker daemon identity mismatch.');
                }
                $this->daemonVerifiedAt = microtime(true);
            }
            // The final collection owns one container and needs no reconciliation: it skips the
            // list and the event stream entirely and goes straight to the drain.
            if (null !== $finalContainer) {
                $ids = [$finalContainer => true];
                $admittedEvents = [];
            } else {
                if (microtime(true) >= $this->listRefreshAt) {
                    // The list is the authoritative reconciliation once a minute; between lists the
                    // event stream maintains the id set.
                    $this->listRefreshAt = microtime(true) + 60;
                    $containers = $this->docker->json('/containers/json?all=1');
                    $this->containerIds = array_fill_keys(array_column($containers, 'Id'), true);
                    $this->containersListed = true;
                    $this->drainedContainers = array_intersect_key($this->drainedContainers, $this->containerIds);
                    foreach ($this->sourceStates as $knownId => $known) {
                        if (isset($known['container']) && !isset($this->containerIds[$known['container']])) {
                            $known['available'] = false;
                            if (!($known['finalCheckpoint'] ?? false)) {
                                $known['status'] = 'gap';
                                $known['issues'] = ['Container disappeared before a final collection could be verified.'];
                            }
                            $this->index->upsertSource($known);
                            $this->sourceStates[$knownId] = $known;
                        }
                    }
                }
                $admittedEvents = $this->drainEvents();
                $ids = $this->containerIds;
            }
            $this->containerInspections = array_intersect_key($this->containerInspections, $ids);
            foreach (array_keys($ids) as $id) {
                if (!preg_match('/^[a-f0-9]{12,64}$/D', $id)) {
                    continue;
                }
                $cached = $this->containerInspections[$id] ?? null;
                $container = $cached['payload'] ?? null;
                if (null === $container || $this->final || microtime(true) - $cached['checkedAt'] >= $this->inspectionTtl) {
                    $container = null;
                    try {
                        $container = $this->docker->json('/containers/'.$id.'/json');
                        $this->containerInspections[$id] = ['payload' => $container, 'checkedAt' => microtime(true)];
                    } catch (\Throwable $error) {
                        if ($id === $finalContainer) {
                            throw $error;
                        }
                        if (isset($admittedEvents[$id])) {
                            $eventGroup = $this->config->group(['Labels' => $admittedEvents[$id]]);
                            $this->source($node.':container:'.$id, ['service' => $admittedEvents[$id][$eventGroup['serviceLabel'] ?? 'com.docker.compose.service'] ?? 'container', 'container' => $id, 'kind' => 'container', 'available' => false, 'status' => 'gap', 'issues' => ['Admitted container exited before logs could be collected.']]);
                        }
                        foreach ($this->sourceStates as $knownId => $known) {
                            if (($known['container'] ?? null) === $id) {
                                $known['available'] = false;
                                $known['status'] = 'gap';
                                $known['issues'] = ['Admitted container unavailable during discovery.'];
                                $this->index->upsertSource($known);
                                $this->sourceStates[$knownId] = $known;
                            }
                        }
                        continue;
                    }
                }
                try {
                    if (!$this->final && ($this->drainedContainers[$id] ?? null) === self::generation($container)) {
                        continue;
                    }
                    if ($this->config->admits($container)) {
                        $this->container($container);
                    } elseif ($id === $finalContainer) {
                        throw new \RuntimeException('Container is not admitted.');
                    }
                } catch (\Throwable $error) {
                    if ($id === $finalContainer) {
                        throw $error;
                    }
                    if ($this->config->admits($container)) {
                        continue;
                    }
                }
            }
            $this->source($node.':docker', ['id' => $daemonSource, 'service' => 'docker', 'kind' => 'collector', 'status' => 'ready', 'eventCursor' => $this->eventsSince], heartbeat: true);
        } catch (\Throwable $error) {
            $this->drainedContainers = [];
            $this->source($node.':docker', ['id' => $daemonSource, 'service' => 'docker', 'kind' => 'collector', 'available' => false, 'status' => 'gap', 'issues' => [$error->getMessage()]], heartbeat: true);
            foreach ($this->sourceStates as $known) {
                if (($known['kind'] ?? '') === 'container') {
                    $known['available'] = false;
                    $known['status'] = 'gap';
                    $known['issues'] = ['Docker host collection unavailable.'];
                    $this->index->upsertSource($known);
                }
            }
            if (null !== $finalContainer) {
                throw $error;
            }
        }
    }

    /** @param array<string, mixed> $container */
    private static function generation(array $container): string
    {
        return $container['State']['StartedAt'] ?? $container['Id'];
    }

    /** @param array<string, mixed> $container */
    private function container(array $container): void
    {
        $id = $container['Id'];
        $group = $this->config->group($container);
        $labels = $container['Config']['Labels'] ?? [];
        $service = $labels[$group['serviceLabel'] ?? 'com.docker.compose.service'] ?? $container['Name'] ?? 'container';
        if ($this->final) {
            $this->finalService = $service;
        }
        $identity = $this->config->get('nodeId').':container:'.$id;
        $sourceId = LogIndex::sourceId($identity);
        $generation = self::generation($container);
        if (isset($this->dockerProgress[$sourceId]) && $this->dockerProgress[$sourceId]['generation'] !== $generation) {
            unset($this->dockerSessions[$sourceId], $this->dockerProgress[$sourceId], $this->connectedSources[$sourceId]);
        }
        $continuedSession = isset($this->dockerSessions[$sourceId]);
        if (!$continuedSession) {
            $checkpoint = $this->index->checkpoint($sourceId) ?? [];
            $uncertain = isset($checkpoint['timestamp']) && !isset($this->connectedSources[$sourceId]);
            $issues = [];
            if ($uncertain) {
                self::note($issues, 'Docker reconnect retention cannot prove uninterrupted history.');
            }
            $driver = $container['HostConfig']['LogConfig']['Type'] ?? '';
            if (!in_array($driver, ['json-file', 'local', 'journald'], true)) {
                self::note($issues, 'Logging driver has no verified replay coverage: '.$driver);
            }
            // counts holds, for each timestamp from the latest record watermark on, how often each
            // record was seen there; observedBoundary the same for the checkpoint's own timestamp.
            $this->dockerProgress[$sourceId] = ['finalSnapshot' => $this->final, 'generation' => $generation, 'checkpoint' => $checkpoint, 'sequence' => $checkpoint['sequence'] ?? 0, 'uncertain' => $uncertain, 'issues' => $issues, 'limitations' => [], 'counts' => [], 'watermark' => null, 'observedBoundary' => [], 'boundaryChecked' => [] === ($checkpoint['boundary'] ?? []), 'delivered' => false, 'pastBoundary' => false, 'lastTimestamp' => $checkpoint['timestamp'] ?? null, 'retainedFrom' => $this->sourceStates[$sourceId]['retainedFrom'] ?? null];
            $path = '/containers/'.$id.'/logs?'.http_build_query(['stdout' => 1, 'stderr' => 1, 'timestamps' => 1, 'follow' => 1, 'since' => isset($checkpoint['timestamp']) ? DockerClient::timestampCursor($checkpoint['timestamp']) : 0]);
            $this->dockerSessions[$sourceId] = new DockerLogSession($this->docker, $path, $container['Config']['Tty'] ?? false, 0.05);
        }
        $session = $this->dockerSessions[$sourceId];
        $progress = &$this->dockerProgress[$sourceId];
        // A first sighting or a continuing backlog announces itself before collection so a checkpoint can
        // be saved mid-stream; a live-followed stream skips the announcement, or its row would flip
        // between catching_up and following every cycle.
        if (!isset($this->sourceStates[$sourceId]) || ($continuedSession && !$session->settled())) {
            $this->source($identity, ['service' => $service, 'kind' => 'container', 'container' => $id, 'generation' => $generation, 'status' => 'catching_up', 'issues' => array_values($progress['issues'])]);
        }
        try {
            $complete = $session->collect(function (array $item) use (&$progress, $group, $sourceId, $generation, $service): void {
                $timestamp = $item['timestamp'];
                $boundaryTimestamp = $progress['checkpoint']['timestamp'] ?? null;
                $progress['lastTimestamp'] = max($progress['lastTimestamp'] ?? $timestamp, $timestamp);
                $progress['delivered'] = true;
                $progress['pastBoundary'] = $progress['pastBoundary'] || $timestamp > $boundaryTimestamp;
                $watermark = $item['checkpointTimestamp'];
                if ($watermark !== $progress['watermark']) {
                    $progress['watermark'] = $watermark;
                    $progress['counts'] = array_filter($progress['counts'], static fn (int|string $at): bool => (string) $at >= $watermark, ARRAY_FILTER_USE_KEY);
                }
                $fingerprint = hash('xxh128', $item['stream']."\0".$timestamp."\0".$item['raw']);
                if ($timestamp === $boundaryTimestamp) {
                    $occurrence = $progress['observedBoundary'][$fingerprint] = ($progress['observedBoundary'][$fingerprint] ?? 0) + 1;
                } else {
                    $occurrence = $progress['counts'][$timestamp][$fingerprint] = ($progress['counts'][$timestamp][$fingerprint] ?? 0) + 1;
                }
                if (!$progress['uncertain'] && $timestamp === $boundaryTimestamp && $occurrence <= ($progress['checkpoint']['boundary'][$fingerprint] ?? 0)) {
                    return;
                }
                if (isset($group['requestHost'])) {
                    $json = json_decode($item['raw'], true);
                    $host = $json['host'] ?? $json['request']['host'] ?? null;
                    if ($host !== $group['requestHost']) {
                        if (!is_string($host) || '' === $host) {
                            self::note($progress['issues'], 'Gateway records without an attributable request host are excluded.');
                        } else {
                            self::note($progress['limitations'], 'Gateway collection is restricted to the configured request host.');
                        }
                        $this->index->saveCheckpoint($sourceId, $this->dockerCheckpoint($progress, $watermark));
                        return;
                    }
                }
                $record = (new LogNormalizer())->normalize($item['raw'], ['timestamp' => $timestamp, 'node' => $this->config->get('nodeId'), 'service' => $service, 'stream' => $item['stream']]);
                $progress['retainedFrom'] ??= $record['timestamp'];
                if ($progress['uncertain'] && $timestamp <= ($progress['checkpoint']['resumeThrough'] ?? $progress['checkpoint']['timestamp'] ?? $timestamp)) {
                    $record['extra']['collectionReplay'] = ['uncertain' => true, 'reason' => 'Docker timestamp boundary has no durable byte position.'];
                }
                ++$progress['sequence'];
                $this->index->append($sourceId, $generation, $progress['sequence'], $record, $this->dockerCheckpoint($progress, $watermark));
            }, seconds: $this->final ? max(0.01, min(1, $this->finalDeadline - microtime(true))) : 1);
            $safeTimestamp = $session->checkpointTimestamp();
            if (null !== $safeTimestamp) {
                $this->index->saveCheckpoint($sourceId, $this->dockerCheckpoint($progress, $safeTimestamp));
            }
            // A session opened at a checkpoint is re-delivered the records at its timestamp before
            // any later one. Once a later record arrived, the stream ended, or a drain settled after
            // dockerd began sending, a boundary record still missing means rotation. A drain that
            // settles before the first record proves nothing: dockerd may still be seeking to the
            // cursor.
            $settled = $session->settled();
            if (!$progress['boundaryChecked'] && ($complete || $progress['pastBoundary'] || ($settled && $progress['delivered']))) {
                $progress['boundaryChecked'] = true;
                foreach ($progress['checkpoint']['boundary'] as $fingerprint => $count) {
                    if (($progress['observedBoundary'][$fingerprint] ?? 0) < $count) {
                        self::note($progress['issues'], 'Docker replay boundary is missing; retained history may have rotated.');
                        break;
                    }
                }
            }
            // A followed stream ends only when the daemon closed it: the container stopped or the
            // connection broke. A checkpoint at the session's last timestamp counts every record
            // there in its boundary, so this process reconnects from it without a replay.
            if ($complete) {
                if ($safeTimestamp === $progress['lastTimestamp']) {
                    $this->connectedSources[$sourceId] = true;
                } else {
                    unset($this->connectedSources[$sourceId]);
                }
                unset($this->dockerSessions[$sourceId]);
                // The daemon ends a stopped container's stream after its last record, and only a
                // restart, which starts a new generation, adds to that log.
                if (false === ($container['State']['Running'] ?? null)) {
                    $this->drainedContainers[$id] = $generation;
                }
            }
            $issues = array_values($progress['issues']);
            // A followed stream never reaches an EOF while the container runs, so a drain that ended
            // on an expired window is the live-followed state, not a backlog in progress.
            $following = $complete || $settled;
            $this->source($identity, ['service' => $service, 'kind' => 'container', 'container' => $id, 'generation' => $generation, 'retainedFrom' => $progress['retainedFrom'], 'finalCheckpoint' => $this->final && $complete && $progress['finalSnapshot'], 'status' => [] !== $issues ? 'gap' : ($following ? 'following' : 'catching_up'), 'issues' => $issues, 'limitations' => array_values($progress['limitations'])]);
            if ($this->final && microtime(true) < $this->finalDeadline && (!$complete || !$progress['finalSnapshot'])) {
                $this->container($container);
                return;
            }
            if ($this->final && (!$complete || !$progress['finalSnapshot'])) {
                throw new \RuntimeException('Final Docker collection has more history to collect.');
            }
        } catch (\Throwable $error) {
            unset($this->dockerSessions[$sourceId], $this->dockerProgress[$sourceId], $this->connectedSources[$sourceId]);
            $this->source($identity, ['service' => $service, 'kind' => 'container', 'finalCheckpoint' => false, 'available' => $error instanceof LogStorageLimitException, 'status' => 'gap', 'issues' => [mb_strcut($error->getMessage(), 0, 1024, 'UTF-8')]]);
            throw $error;
        }
    }

    /** @param array<string,mixed> $progress
     * @return array<string,mixed>
     */
    private function dockerCheckpoint(array $progress, string $timestamp): array
    {
        return ['timestamp' => $timestamp, 'boundary' => self::storedAt($progress, $timestamp), 'sequence' => $progress['sequence'], 'resumeThrough' => $progress['lastTimestamp']];
    }

    /**
     * How often each record at the timestamp has been stored, by fingerprint: a session resumed
     * there in this process skips that many, and any resume expects to see them again. At the
     * session's own checkpoint timestamp, a certain session also counts what its checkpoint
     * stored before, since a boundary record may not have been re-delivered yet.
     * @param array<string,mixed> $progress
     * @return array<string,int>
     */
    private static function storedAt(array $progress, string $timestamp): array
    {
        if ($timestamp !== ($progress['checkpoint']['timestamp'] ?? null)) {
            return $progress['counts'][$timestamp] ?? [];
        }
        $stored = $progress['uncertain'] ? [] : ($progress['checkpoint']['boundary'] ?? []);
        foreach ($progress['observedBoundary'] as $fingerprint => $count) {
            $stored[$fingerprint] = max($stored[$fingerprint] ?? 0, $count);
        }

        return $stored;
    }

    /** Keyed by the message, so a condition met by every record of a backlog is held once.
     * @param array<string,string> $messages
     */
    private static function note(array &$messages, string $message): void
    {
        $messages[$message] = $message;
    }

    /** @param array<string, mixed> $root */
    private function files(array $root): void
    {
        $rootPath = $root['path'];
        if (is_link($rootPath) || !is_dir($rootPath) || realpath($rootPath) !== rtrim($rootPath, '/')) {
            $optionalMissing = ($root['optional'] ?? false) && !file_exists($rootPath) && !is_link($rootPath);
            $this->fileFailure = !$optionalMissing || $this->fileFailure;
            $this->reconcileFiles($rootPath, []);
            unset($this->fileInventories[$rootPath]);
            $this->source('root:'.$rootPath, ['service' => $root['service'], 'kind' => 'file', 'available' => false, 'status' => $optionalMissing ? 'ready' : 'gap', 'issues' => $optionalMissing ? [] : ['Configured file root unavailable or not canonical.']], false);
            return;
        }
        if (isset($this->sourceStates[LogIndex::sourceId('root:'.$rootPath)])) {
            $this->source('root:'.$rootPath, ['service' => $root['service'], 'kind' => 'file', 'available' => true, 'status' => 'ready', 'issues' => []], false);
        }
        // Discovery walks a root only when one of its directories lists other entries than before.
        if ($this->final || !($this->fileInventories[$rootPath]['complete'] ?? false) || $this->rootTreeChanged($rootPath)) {
            $this->discoverFiles($root, $rootPath);
        }
        $inventory = $this->fileInventories[$rootPath];
        $now = microtime(true);
        $readablePaths = [];
        $archiveMembers = [];
        foreach ($inventory['entries'] as $entry) {
            $path = $entry['path'];
            if (!$this->final && $now < $this->fileLooks[$path]) {
                $readablePaths[$path] = true;
                continue;
            }
            clearstatcache(true, $path);
            $stat = @stat($path);
            if (false === $stat) {
                // Removed since its directory was listed: the next cycle lists the root again.
                unset($this->fileInventories[$rootPath]);
                continue;
            }
            $identity = $this->config->get('nodeId').':file:'.$path;
            $observation = null;
            try {
                if (!is_readable($path)) {
                    throw new \RuntimeException('Admitted log file is unreadable.');
                }
                if (preg_match('/\.(bz2|xz|zst|tar|tgz|7z|rar)$/iD', $path)) {
                    throw new \RuntimeException('Unsupported log archive format.');
                }
                if ($entry['archive']) {
                    $signature = $stat['ino'].':'.$stat['size'].':'.$stat['mtime'].':'.$stat['ctime'];
                    $observation = $this->archiveObservations[$path] ?? null;
                    // Timestamps count whole seconds, so an archive written shortly before its check is read once more.
                    if (null === $observation || $observation['signature'] !== $signature || ($now - $observation['checkedAt'] >= 60 && $observation['checkedAt'] - $stat['ctime'] < 60)) {
                        if ($stat['size'] > 268435456) {
                            throw new \RuntimeException('Archive exceeds compressed byte bound.');
                        }
                        $archive = new ArchiveReader();
                        $observation = ['signature' => $signature, 'generation' => ($this->archiveHasher)($path), 'members' => $archive->members($path), 'checkedAt' => microtime(true)];
                        $archiveMembers[$path] = $observation['members'];
                        foreach ($observation['members'] as $member) {
                            $this->archive($identity, $path, $member, $root, $archive, $observation['generation']);
                        }
                        // A refused or failed read left a file-level source for the archive; a full read supersedes it.
                        if (isset($this->sourceStates[LogIndex::sourceId($identity)])) {
                            $this->source($identity, ['service' => $root['service'], 'kind' => 'file', 'originPath' => $path, 'originRoot' => $rootPath, 'originError' => null, 'status' => 'archived', 'issues' => []]);
                        }
                        $this->archiveObservations[$path] = $observation;
                    }
                    $archiveMembers[$path] = $observation['members'];
                } else {
                    $this->file($identity, $path, $root, $stat);
                }
                $readablePaths[$path] = true;
                if ($entry['archive'] || $this->fileObservations[$path]['read']) {
                    $this->fileLooks[$path] = $this->nextLook($stat['mtime'], $now);
                }
            } catch (\Throwable $error) {
                $this->fileFailure = true;
                unset($this->fileObservations[$path]);
                $storageLimited = $error instanceof LogStorageLimitException;
                if ($storageLimited) {
                    $readablePaths[$path] = true;
                    if (null !== $observation) {
                        $archiveMembers[$path] = $observation['members'];
                    }
                }
                $originError = $storageLimited ? null : ($entry['archive'] && is_readable($path) ? 'archive' : 'read');
                // A refusal is backpressure: the checkpoint stays on the last accepted record and the
                // next read resumes there, so the source is catching up, and a gap it reported stays.
                foreach ($this->sourceStates as $knownId => $known) {
                    if (($known['originPath'] ?? null) === $path) {
                        $known['available'] = $storageLimited;
                        $known['originError'] = $originError;
                        $known['status'] = match (true) {
                            !$storageLimited => 'error',
                            'gap' === ($known['status'] ?? null) => 'gap',
                            default => 'catching_up',
                        };
                        $known['issues'] = array_values(array_unique([...$known['issues'], mb_strcut($error->getMessage(), 0, 1024, 'UTF-8')]));
                        $this->index->upsertSource($known);
                        $this->sourceStates[$knownId] = $known;
                    }
                }
                $this->source($identity, ['service' => $root['service'], 'kind' => 'file', 'originPath' => $path, 'originRoot' => $rootPath, 'originError' => $originError, 'available' => $storageLimited, 'status' => $storageLimited ? 'catching_up' : 'error', 'issues' => [$error->getMessage()]]);
            }
        }
        if ($inventory['complete']) {
            $this->reconcileFiles($rootPath, $readablePaths, $archiveMembers);
        }
    }

    /** @param array<string,mixed> $root */
    private function discoverFiles(array $root, string $rootPath): void
    {
        $listedAt = time();
        $listings = [$rootPath => []];
        $entries = [];
        $complete = true;
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($rootPath, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            if (++$count > 10000) {
                $complete = false;
                $this->source('root:'.$rootPath, ['service' => $root['service'], 'kind' => 'file', 'status' => 'gap', 'issues' => ['File inventory exceeds scan bound.']]);
                break;
            }
            $path = $file->getPathname();
            $listings[dirname($path)][] = basename($path);
            if ($file->isDir()) {
                // Every visited directory joins the listing set, so a file appearing in a
                // previously empty directory is discovered through that directory's listing.
                if (!$file->isLink()) {
                    $listings[$path] ??= [];
                }
                continue;
            }
            if ($file->isLink() || !$file->isFile() || !str_starts_with((string) realpath($path), $rootPath.'/')) {
                continue;
            }
            $entries[] = ['path' => $path, 'archive' => 1 === preg_match('/\.(gz|zip)$/iD', $path)];
        }
        $directories = [];
        foreach ($listings as $directory => $names) {
            sort($names);
            $directories[$directory] = ['names' => $names, 'mtime' => (int) @filemtime($directory), 'listedAt' => $listedAt, 'look' => 0.0];
        }
        $present = array_fill_keys(array_column($entries, 'path'), 0.0);
        $removed = array_filter(array_diff_key($this->fileLooks, $present), static fn (string $path): bool => str_starts_with($path, $rootPath.'/'), ARRAY_FILTER_USE_KEY);
        $this->fileLooks = array_diff_key($this->fileLooks, $removed) + $present;
        $this->fileObservations = array_diff_key($this->fileObservations, $removed);
        $this->archiveObservations = array_diff_key($this->archiveObservations, $removed);
        $this->fileInventories[$rootPath] = ['directories' => $directories, 'entries' => $entries, 'complete' => $complete];
    }

    /**
     * Creating, removing or renaming an entry moves its directory's mtime, which counts whole
     * seconds here. A listing taken in the second of a change may predate a later change of the
     * same second, so the directory is listed again until its mtime lies behind its listing.
     */
    private function rootTreeChanged(string $rootPath): bool
    {
        $now = microtime(true);
        foreach ($this->fileInventories[$rootPath]['directories'] as $directory => $known) {
            if ($now < $known['look']) {
                continue;
            }
            clearstatcache(true, $directory);
            $mtime = @filemtime($directory);
            if (false === $mtime) {
                return true;
            }
            if ($mtime !== $known['mtime'] || $mtime >= $known['listedAt'] - 1) {
                $listedAt = time();
                $names = array_values(array_diff(@scandir($directory) ?: [], ['.', '..']));
                sort($names);
                if ($names !== $known['names']) {
                    return true;
                }
                $known = ['names' => $names, 'mtime' => $mtime, 'listedAt' => $listedAt, 'look' => 0.0];
            }
            // A new boot adds a directory to the root itself, so that one is looked at every cycle.
            $known['look'] = $directory === $rootPath ? 0.0 : $this->nextLook($mtime, $now);
            $this->fileInventories[$rootPath]['directories'][$directory] = $known;
        }

        return false;
    }

    /** @param array<string,bool> $readablePaths
     * @param array<string,list<string>> $archiveMembers
     */
    private function reconcileFiles(string $root, array $readablePaths, array $archiveMembers = []): void
    {
        foreach ($this->sourceStates as $id => $source) {
            if (($source['originRoot'] ?? null) !== $root) {
                continue;
            }
            $available = isset($readablePaths[$source['originPath']]);
            if ($available && 'archive' === ($source['kind'] ?? null)) {
                $available = in_array($source['member'] ?? '', $archiveMembers[$source['originPath']] ?? $this->archiveObservations[$source['originPath']]['members'] ?? [], true);
            }
            if (($source['available'] ?? null) !== $available) {
                $source['available'] = $available;
                $this->index->upsertSource($source);
                $this->sourceStates[$id] = $source;
            }
        }
    }

    /**
     * Reads a file whose stat signature moved, and on every cycle until its checkpoint reaches the
     * end: a backlog takes several reads, and a last record without a successor waits out the grace.
     * @param array<string, mixed> $root
     * @param array<int|string, int> $stat
     */
    private function file(string $identity, string $path, array $root, array $stat): void
    {
        $signature = $stat['ino'].':'.$stat['size'].':'.$stat['mtime'];
        $observation = $this->fileObservations[$path] ?? null;
        if (null === $observation || $signature !== $observation['signature']) {
            $observation = ['signature' => $signature, 'since' => microtime(true), 'read' => false];
        }
        $this->fileObservations[$path] = $observation;
        if ($observation['read']) {
            return;
        }
        if (!$this->readableOrigin($path, $root['path'])) {
            throw new \RuntimeException('Admitted log file is unreadable.');
        }
        $sourceId = LogIndex::sourceId($identity);
        $this->source($identity, ['service' => $root['service'], 'kind' => 'file', 'originPath' => $path, 'originRoot' => $root['path'], 'originError' => null]);
        $previousCheckpoint = $this->index->checkpoint($sourceId) ?? [];
        $graceFlush = !$this->final && microtime(true) - $observation['since'] > 1;
        $result = (new FileRecordReader())->read($path, $previousCheckpoint, $this->final || $graceFlush);
        foreach ($result['records'] as $position => $item) {
            if ('collection-gaps.jsonl' === basename($path)) {
                $gap = json_decode($item['raw'], true);
                if ('gap' === ($gap['coverage'] ?? null)) {
                    $result['issues'][] = 'Worker retirement reported an incomplete final collection.';
                }
            }
            $record = (new LogNormalizer())->normalize($item['raw'], ['node' => $this->config->get('nodeId'), 'service' => $root['service'], 'stream' => 'file']);
            if (0 === $position && ($previousCheckpoint['graceFlushed'] ?? false) && (($previousCheckpoint['graceFlushedPartialLine'] ?? false) || !FileRecordReader::startsRecord(strtok($item['raw'], "\n") ?: ''))) {
                $record['extra']['collectionFragment'] = ['previousGeneration' => $previousCheckpoint['generation'], 'previousSequence' => $previousCheckpoint['graceFlushedSequence'], 'reason' => 'Continuation arrived after the stable-file grace flush.'];
            }
            $checkpoint = array_replace($result['checkpoint'], ['offset' => $result['records'][$position + 1]['offset'] ?? $result['checkpoint']['offset'], 'graceFlushed' => $graceFlush && $position === array_key_last($result['records']), 'graceFlushedSequence' => $item['offset'], 'graceFlushedPartialLine' => !str_ends_with($item['raw'], "\n")]);
            $this->index->append($sourceId, (string) $result['checkpoint']['generation'], $item['offset'], $record, $checkpoint);
        }
        $this->source($identity, ['service' => $root['service'], 'kind' => 'file', 'originPath' => $path, 'originRoot' => $root['path'], 'originError' => null, 'status' => [] === $result['issues'] ? 'following' : 'gap', 'issues' => $result['issues']]);
        $this->fileObservations[$path]['read'] = $result['checkpoint']['offset'] >= $stat['size'];
    }

    /** @param array<string, mixed> $root */
    private function archive(string $identity, string $path, string $member, array $root, ArchiveReader $archive, string $generation): void
    {
        $identity .= ':member:'.$member;
        $sourceId = LogIndex::sourceId($identity);
        $checkpoint = $this->index->checkpoint($sourceId);
        $fields = ['name' => basename($path).':'.$member, 'archive' => basename($path), 'member' => $member, 'originPath' => $path, 'originRoot' => $root['path'], 'originError' => null, 'service' => $root['service'], 'kind' => 'archive'];
        // The source merge keeps the issues a write leaves out, so a member that is fully read states
        // an empty list, or a refusal's issue would outlast the read that recovered from it.
        $archived = [...$fields, 'status' => 'archived', 'issues' => []];
        if (($checkpoint['generation'] ?? '') === $generation && ($checkpoint['complete'] ?? false)) {
            $this->source($identity, $archived);
            return;
        }
        $this->source($identity, [...$fields, 'status' => 'catching_up']);
        $sequence = 0;
        foreach ($archive->records($path, $member) as $raw) {
            $record = (new LogNormalizer())->normalize($raw, ['node' => $this->config->get('nodeId'), 'service' => $root['service'], 'stream' => 'archive']);
            $this->index->append($sourceId, $generation, ++$sequence, $record, ['generation' => $generation, 'complete' => false]);
        }
        if ($sequence > 0) {
            $this->index->append($sourceId, $generation, $sequence, $record, ['generation' => $generation, 'complete' => true]);
        }
        $this->source($identity, $archived);
    }

    public function finalGap(string $containerId): void
    {
        $this->source($this->config->get('nodeId').':checkpoint:'.$containerId, ['service' => 'docker', 'kind' => 'collector', 'available' => false, 'status' => 'gap', 'issues' => ['Final collection deadline expired or collection failed.']]);
    }

    /** @param array<string, mixed> $fields */
    private function source(string $identity, array $fields, bool $preserveGap = true, bool $heartbeat = false): void
    {
        $id = LogIndex::sourceId($identity);
        $successful = in_array($fields['status'] ?? 'following', ['following', 'archived', 'ready'], true);
        $previous = $this->sourceStates[$id] ?? [];
        if ($preserveGap && 'gap' === ($previous['status'] ?? null)) {
            $fields['status'] = 'gap';
            $fields['issues'] = array_merge($previous['issues'], $fields['issues'] ?? []) |> array_unique(...) |> array_values(...);
        }
        $source = array_replace(['id' => $id, 'name' => $identity, 'node' => $this->config->get('nodeId'), 'status' => 'following', 'issues' => []], $previous, $fields, ['lastAttemptAt' => gmdate('c'), 'available' => $fields['available'] ?? true]);
        if ($successful) {
            $source['lastCollectedAt'] = gmdate('c');
        }
        // The sole writer holds this state in memory; a cycle rewrites a row only when something
        // other than the liveness timestamps or the advancing event cursor moved. The heartbeat
        // row alone refreshes its timestamps on the TTL cadence, proving a quiet collector alive.
        $changed = false;
        foreach ($source as $key => $value) {
            if (!in_array($key, ['lastAttemptAt', 'lastCollectedAt', 'eventCursor'], true) && (!array_key_exists($key, $previous) || $previous[$key] !== $value)) {
                $changed = true;
                break;
            }
        }
        if ($changed || ($heartbeat && microtime(true) - ($this->sourceWrites[$id] ?? 0.0) >= $this->sourceTimestampTtl)) {
            $this->index->upsertSource($source);
            $this->sourceWrites[$id] = microtime(true);
        }
        $this->sourceStates[$id] = $source;
    }
}
