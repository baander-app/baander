<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use Baander\Core\EnvironmentVariable;
use Closure;

/**
 * Each executable child owns a fresh kernel and at most one claimed media job, on one native
 * slot. A disc menu child encodes its menu videos on a video slot, but a session that hands a
 * title to the player keeps its runtime parked without one: the child gives the slot back over
 * its slot channel and asks again before the menu resumes. A waiting child is granted the next
 * free slot under a new generation before any new job is admitted. Remux deployments encode no
 * video, so they run no disc menus.
 */
final class MediaWorkerRunner
{
    /** The disc menu child's end of its slot channel, which the environment variable names. */
    public const int SLOT_CHANNEL_DESCRIPTOR = 4;
    public const string SLOT_CHANNEL_ENVIRONMENT = 'BAANDER_MEDIA_SLOT_CHANNEL';

    /** A child line on the slot channel: it gave its slot back, or it needs one. */
    public const string PARK = 'park';
    public const string RESUME = 'resume';

    /** Bytes of unanswered channel input after which a child's line is malformed. */
    private const int CHANNEL_LINE_BYTES = 64;

    /**
     * @var array<string, array{process: resource, kind: string, slot: ?string, channel: resource|null, buffer: string, waiting: bool}>
     *      a parked disc menu child holds no slot; a waiting one asked for one
     */
    private array $children = [];

    /** @var array<string, int> */
    private array $slotGenerations = [];

    /**
     * @param resource|null $childOutput where each child's standard output and standard error go: by
     *        default the worker's standard error, which carries the log records of every worker role,
     *        so a child's records reach the container output as well as the per-boot log file
     */
    public function __construct(
        private readonly TranscodeExecutionOwnershipPort $video,
        private readonly AudioRenditionRuntimePort $audio,
        private readonly DiscMenuSessionStoreInterface $discMenus,
        private readonly MediaWorkerAuthorityInterface $authority,
        private readonly DeploymentProfile $deploymentProfile,
        private readonly string $jobScript = __DIR__ . '/../../../../bin/worker-media-job.php',
        private readonly string $phpBinary = PHP_BINARY,
        private readonly mixed $childOutput = null,
        private readonly float $pendingCadenceSeconds = 0.25,
        private readonly float $authorityCadenceSeconds = 1.0,
    ) {}

    /** @param Closure():void|null $ready */
    public function runUntilSignalled(?Closure $ready = null): void
    {
        $stopping = false;
        $previousAsync = pcntl_async_signals(true);
        $term = pcntl_signal_get_handler(SIGTERM);
        $interrupt = pcntl_signal_get_handler(SIGINT);
        $stop = static function () use (&$stopping): void { $stopping = true; };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        try {
            $this->run(static function () use (&$stopping): bool { return $stopping; }, $ready);
        } finally {
            pcntl_signal(SIGTERM, $term);
            pcntl_signal(SIGINT, $interrupt);
            pcntl_async_signals($previousAsync);
        }
    }

    /** @param Closure():bool $stopRequested @param Closure():void|null $ready */
    public function run(Closure $stopRequested, ?Closure $ready = null): void
    {
        try {
            $this->authority->assertActive();
            // Every connection to runtime state must work before readiness is possible.
            $this->video->pending(1);
            $this->audio->pending(1);
            $this->discMenus->pending(1);
            if ($this->shouldStop($stopRequested)) {
                return;
            }
            $ready?->__invoke();
            // The asks run on cadences; every event that frees a slot resets the pending gate.
            $nextPendingQuery = 0.0;
            $nextAuthorityCheck = 0.0;
            while (!$this->shouldStop($stopRequested)) {
                $now = hrtime(true) / 1e9;
                $busySlots = $this->busySlots();
                $this->reap(true);
                if ($now >= $nextAuthorityCheck) {
                    $this->authority->assertActive();
                    $nextAuthorityCheck = $now + $this->authorityCadenceSeconds;
                }
                $this->readSlotChannels();
                $this->grantWaitingSlots();
                $videoSlotFree = $this->freeSlot('video') !== null;
                $audioSlotFree = $this->freeSlot('audio') !== null;
                // A slot freeing - a child exiting or a parked menu giving its slot back - is the
                // event that admits work; the next query is immediate, not on the cadence.
                if ($this->busySlots() < $busySlots) {
                    $nextPendingQuery = 0.0;
                }
                $pendingDue = ($videoSlotFree || $audioSlotFree) && $now >= $nextPendingQuery;
                if ($pendingDue) {
                    $nextPendingQuery = $now + $this->pendingCadenceSeconds;
                }
                $videos = $pendingDue && $videoSlotFree ? $this->video->pending(100) : [];
                $menus = $pendingDue && $videoSlotFree && $this->runsDiscMenus() ? $this->discMenus->pending(100) : [];
                $audios = $pendingDue && $audioSlotFree ? $this->audio->pending(100) : [];
                // Interleave the queues so shared slots admit every kind under backlog.
                for ($index = 0; $index < max(count($videos), count($menus), count($audios)); ++$index) {
                    if ($this->shouldStop($stopRequested)) {
                        return;
                    }
                    if (isset($videos[$index])) {
                        $this->launch('video', $videos[$index]->jobId->toString(), $stopRequested);
                    }
                    if (isset($menus[$index])) {
                        $this->launch('disc-menu', $menus[$index]->toString(), $stopRequested);
                    }
                    if (isset($audios[$index])) {
                        $this->launch('audio', $audios[$index]->key, $stopRequested);
                    }
                }
                usleep(50000);
            }
        } finally {
            // Admission is already closed: no replacement may launch after this point.
            $this->drain();
        }
    }

    /** @param Closure():bool $stopRequested
     * @phpstan-impure
     */
    private function shouldStop(Closure $stopRequested): bool
    {
        return $stopRequested();
    }

    /** Disc menus encode video, which a remux deployment never does, not even on its copy slots. */
    private function runsDiscMenus(): bool
    {
        return !$this->deploymentProfile->isRemux();
    }

    /** @param Closure():bool $stopRequested */
    private function launch(string $kind, string $key, Closure $stopRequested): void
    {
        $childKey = $kind . ':' . $key;
        if (isset($this->children[$childKey])) {
            return;
        }
        $slot = $this->freeSlot($kind);
        if ($slot === null) {
            return;
        }
        $this->authority->assertActive();
        if ($this->shouldStop($stopRequested)) {
            return;
        }
        $generation = $this->nextGeneration($slot);
        $environment = array_replace(getenv(), [
            EnvironmentVariable::BAANDER_NATIVE_CLIENT_ID => $slot,
            EnvironmentVariable::BAANDER_NATIVE_CLIENT_GENERATION => (string) $generation,
        ]);
        // The worker's standard output keeps only its own lifecycle events, such as its readiness.
        $output = $this->childOutput ?? STDERR;
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output, 3 => STDERR];
        $channel = null;
        if ($kind === 'disc-menu') {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new \RuntimeException('Media slot channel could not be created.');
            }
            [$channel, $descriptors[self::SLOT_CHANNEL_DESCRIPTOR]] = $pair;
            $environment[self::SLOT_CHANNEL_ENVIRONMENT] = (string) self::SLOT_CHANNEL_DESCRIPTOR;
        }
        // Fresh children inherit authority, with a bounded native slot and launch fence.
        $process = proc_open([$this->phpBinary, $this->jobScript, $kind, $key], $descriptors, $pipes, env_vars: $environment);
        if ($channel !== null) {
            fclose($descriptors[self::SLOT_CHANNEL_DESCRIPTOR]);
            stream_set_blocking($channel, false);
        }
        if (!is_resource($process)) {
            throw new \RuntimeException('Media execution child could not launch.');
        }
        $this->children[$childKey] = ['process' => $process, 'kind' => $kind, 'slot' => $slot, 'channel' => $channel, 'buffer' => '', 'waiting' => false];
    }

    private function nextGeneration(string $slot): int
    {
        $previous = $this->slotGenerations[$slot] ?? 0;
        if ($previous === PHP_INT_MAX) {
            throw new \RuntimeException('Media native client generation is exhausted.');
        }

        return $this->slotGenerations[$slot] = $previous + 1;
    }

    /**
     * Applies what disc menu children said on their slot channels: a parked child's slot is free
     * at once, and a child that asks for one waits for the next free slot. A line outside the
     * grammar closes the channel; the child then fails its session on its own.
     */
    private function readSlotChannels(): void
    {
        foreach ($this->children as $key => $child) {
            $channel = $child['channel'];
            if ($channel === null) {
                continue;
            }
            $read = fread($channel, 1024);
            if ($read === false || ($read === '' && feof($channel))) {
                $this->closeChannel($key);

                continue;
            }
            $buffer = $child['buffer'] . $read;
            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $newline);
                $buffer = substr($buffer, $newline + 1);
                if ($line === self::PARK) {
                    $this->children[$key]['slot'] = null;
                    $this->children[$key]['waiting'] = false;
                } elseif ($line === self::RESUME) {
                    $this->children[$key]['waiting'] = $this->children[$key]['slot'] === null;
                } else {
                    $this->closeChannel($key);

                    continue 2;
                }
            }
            if (strlen($buffer) > self::CHANNEL_LINE_BYTES) {
                $this->closeChannel($key);

                continue;
            }
            $this->children[$key]['buffer'] = $buffer;
        }
    }

    /** Waiting children take free slots in launch order, ahead of any job not yet admitted. */
    private function grantWaitingSlots(): void
    {
        foreach ($this->children as $key => $child) {
            if (!$child['waiting'] || $child['channel'] === null) {
                continue;
            }
            $slot = $this->freeSlot($child['kind']);
            if ($slot === null) {
                return;
            }
            $generation = $this->nextGeneration($slot);
            $grant = sprintf("slot %s %d\n", $slot, $generation);
            if (@fwrite($child['channel'], $grant) !== strlen($grant)) {
                $this->closeChannel($key);

                continue;
            }
            $this->children[$key]['slot'] = $slot;
            $this->children[$key]['waiting'] = false;
        }
    }

    private function closeChannel(string $key): void
    {
        $channel = $this->children[$key]['channel'] ?? null;
        if (is_resource($channel)) {
            fclose($channel);
        }
        $this->children[$key]['channel'] = null;
        $this->children[$key]['waiting'] = false;
    }

    /** The first configured native client of the kind no running child holds; shared copy slots serve every kind. */
    private function freeSlot(string $kind): ?string
    {
        $held = array_filter(array_column($this->children, 'slot'), is_string(...));
        $free = array_diff($this->deploymentProfile->mediaClientIds(self::slotKind($kind)), $held);

        return $free === [] ? null : reset($free);
    }

    /** Slots held by live children; a drop means a child exited or a menu parked its slot away. */
    private function busySlots(): int
    {
        $held = array_filter(array_column($this->children, 'slot'), is_string(...));

        return count($held);
    }

    /** The slot kind a job kind runs on: a disc menu session encodes video. */
    public static function slotKind(string $kind): string
    {
        return $kind === 'disc-menu' ? 'video' : $kind;
    }

    private function reap(bool $requireSuccess): void
    {
        $failed = false;
        foreach ($this->children as $key => $child) {
            $status = proc_get_status($child['process']);
            if ($status['running']) {
                continue;
            }
            $exit = $status['exitcode'];
            $signalled = $status['signaled'];
            if ($requireSuccess && ($signalled || $exit !== 0)) {
                fwrite(STDERR, json_encode([
                    'event' => 'worker_media_child_exit',
                    'kind' => $child['kind'],
                    'exitCode' => $exit,
                    'signalled' => $signalled,
                    'signal' => $status['termsig'],
                ], JSON_THROW_ON_ERROR) . "\n");
            }
            $this->closeChannel($key);
            proc_close($child['process']);
            unset($this->children[$key]);
            $failed = $failed || $signalled || $exit !== 0;
        }
        if ($requireSuccess && $failed) {
            throw new \RuntimeException('Media child exited unexpectedly; deployment containment is required.');
        }
    }

    private function drain(): void
    {
        foreach ($this->children as $child) {
            proc_terminate($child['process'], SIGTERM);
        }
        $deadline = hrtime(true) / 1e9 + 30;
        while ($this->children !== [] && hrtime(true) / 1e9 < $deadline) {
            $this->reap(false);
            if ($this->children !== []) {
                usleep(50000);
            }
        }
        if ($this->children !== []) {
            // Never replace or claim containment of a child whose descendants are uncertain.
            throw new \RuntimeException('Media children exceeded the drain deadline; deployment containment is required.');
        }
    }
}
