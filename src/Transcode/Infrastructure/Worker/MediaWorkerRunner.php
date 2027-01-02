<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkItem;
use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Download\Application\Port\DownloadYieldReason;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\MediaSlotBounds;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\UnansweredQuery;
use App\Shared\Infrastructure\Worker\DescendantOwningLoop;
use App\Shared\Infrastructure\Worker\StopSignals;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use Baander\Core\EnvironmentVariable;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Each executable child owns a fresh kernel and at most one claimed media job, on one native
 * slot. A disc menu child encodes its menu videos on a video slot, but a session that hands a
 * title to the player keeps its runtime parked without one: the child gives the slot back over
 * its slot channel and asks again before the menu resumes. A waiting child is granted the next
 * free slot under a new generation before the cap is applied and before any new job is admitted.
 * A park beyond the cap of parked children ends the longest-parked one whose channel is open. The
 * deployment's slot bounds reserve pooled connections for the cap's children without a slot. An
 * ended child holds its connections until it exits, so while more children than the cap lack a
 * slot, each one beyond it keeps a video slot from new jobs. Remux deployments encode no video,
 * so they run no disc menus and no downloads.
 *
 * Download work takes only video slots live work leaves free. An item is admitted when no live
 * video job or disc menu waits for a slot and none has for the quiet period, a video slot is free
 * and fewer download children run than the download slot limit. Live work that finds no free slot
 * takes a download child's slot back: the runner says `yield live_playback` on the child's slot
 * channel, one child per waiting job, the latest launched first, and the child stops its command,
 * gives its item back and exits; its exit frees the slot. An estimate that finds the limit full
 * takes a download's slot with `yield estimate`. The runner never kills a yielding child, because
 * its command would outlive it in the native daemon; a closed admission stops download children
 * with SIGTERM, which gives their items back to the queue.
 *
 * While a live start waits for its first picture, the other download children hold their work: a
 * start is a live video job whose runtime is pending or accepted, on this worker or another, since
 * the runner cannot tell which host's CPUs its encode shares. The runner says `hold` to every
 * download child it does not take a slot from when it first sees a start, and `release` once every
 * start is ready, gone or past the hold bound; a start past the bound holds no more while its
 * runtime keeps that outcome.
 *
 * Page pictures have a slot of their own in every deployment, so they neither wait for the other
 * kinds nor take a slot from them.
 *
 * A conversion of more than ten minutes of audio leaves the last free audio slot to songs and other
 * short work. A deployment with a single audio slot runs it there, because it could run nowhere else.
 *
 * A query for pending work that the database does not answer leaves the queues for a later step, up
 * to QUEUE_SILENCE_SECONDS. A child that got no answer from the database or the native daemon and
 * has no command there exits with DEFERRED_EXIT. Nothing of it is left behind, so the job runs again
 * in a new child, the first time soon, because a live start waits only a few seconds. Any other
 * failure of a child ends media control, because its command may still run in the native daemon.
 *
 * A step reaps children, serves slot channels and admits pending jobs; it is due every 50 ms,
 * whether the runner's own loop or a cooperative host steps it. A launch, park, grant or reap marks
 * the slot record stale, and a step that ends with a stale record writes the current children to
 * it; a write the database did not take stays stale, and a step tries it again once the authority
 * cadence has passed, so a failing connection is not tried, and warned about, on every step.
 *
 * @phpstan-type Child array{process: resource, kind: string, key: string, session: ?string, launchedAt: DateTimeImmutable, slot: ?string, generation: ?int, channel: resource|null, buffer: string, waiting: bool, parked: ?int, estimate: bool, yielding: bool, held: ?float}
 */
final class MediaWorkerRunner implements DescendantOwningLoop
{
    public const float REAP_INTERVAL_SECONDS = 0.05;

    /** A child's exit status when it got no answer and has no native command (EX_TEMPFAIL). */
    public const int DEFERRED_EXIT = 75;
    /** Seconds until the job of a deferred child runs again, by how often it was deferred; the last one repeats. */
    private const array DEFERRAL_PAUSES = [0.25, 0.5, 1.0, 2.0, 5.0];
    /** A job that was not deferred for this long starts with the first pause again. */
    private const float DEFERRAL_MEMORY_SECONDS = 60.0;
    /**
     * How long the queues may stay without an answer. Authority then still holds only because the
     * lease check opens connections of its own, and a pair that admits nothing has to start again.
     */
    private const float QUEUE_SILENCE_SECONDS = 30.0;

    /** The disc menu child's end of its slot channel, which the environment variable names. */
    public const int SLOT_CHANNEL_DESCRIPTOR = 4;
    public const string SLOT_CHANNEL_ENVIRONMENT = 'BAANDER_MEDIA_SLOT_CHANNEL';

    /** A child line on the slot channel: it gave its slot back, or it needs one. */
    public const string PARK = 'park';
    public const string RESUME = 'resume';
    /** The runner line that ends a parked child's session. */
    public const string END = 'end';
    /** The runner line that takes a download child's slot back, followed by the reason. */
    public const string YIELD = 'yield';
    public const string HOLD = 'hold';
    public const string RELEASE = 'release';

    /** Seconds without live work waiting for a slot before download work is admitted again. */
    public const float DOWNLOAD_QUIET_SECONDS = 10.0;

    /** Seconds a live start holds the download work at most, from when the runner first saw it. */
    public const float DOWNLOAD_HOLD_SECONDS = 10.0;

    /** Seconds between two removals of the page pictures and audio renditions that nobody asks for any more. */
    private const float CLEANUP_SECONDS = 60.0;

    /** Bytes of unanswered channel input after which a child's line is malformed. */
    private const int CHANNEL_LINE_BYTES = 64;

    /**
     * @var array<string, Child>
     *      a parked disc menu child holds no slot, and parked orders it by when it parked; a
     *      waiting one asked for a slot; a yielding download child was told to give its slot back
     *      or to stop; a held one was told to hold for the start first seen at that time
     */
    private array $children = [];

    /** @var array<string, float> when the runner first saw each live start that is not ready yet, by job */
    private array $starts = [];

    private bool $recordStale = false;

    /** Orders parks; the lowest live value is the longest-parked child. */
    private int $parks = 0;

    /** @var array<string, int> */
    private array $slotGenerations = [];

    /** The pending queries and the authority check run on cadences; every event that frees a slot resets the pending gate. */
    private float $nextPendingQuery = 0.0;
    private float $nextAuthorityCheck = 0.0;
    private float $nextCleanup = 0.0;
    private bool $admitting = true;

    /** When a stale slot record whose last write the database did not take is written next. */
    private float $recordRetryAt = 0.0;

    /** When live work last waited for a video slot; download work waits out the quiet period after it. */
    private float $liveWorkWaitedAt = -INF;

    private ?WorkerEncoderStartup $encoders = null;

    /** @var array<string, array{until: float, times: int}> when the job of each deferred child may run again */
    private array $deferred = [];

    /** When the queries for pending work first got no answer, null once they did. */
    private ?float $unansweredSince = null;

    /**
     * @param resource|null $childOutput where each child's standard output and standard error go: by
     *        default the worker's standard error, which carries the log records of every worker role,
     *        so a child's records reach the container output as well as the per-boot log file
     */
    public function __construct(
        private readonly TranscodeExecutionOwnershipPort $video,
        private readonly AudioRenditionRuntimePort $audio,
        private readonly DiscMenuSessionStoreInterface $discMenus,
        private readonly DownloadWorkSourceInterface $downloads,
        private readonly PagePictureBatchesInterface $pages,
        private readonly MediaWorkerAuthorityInterface $authority,
        private readonly MediaSlotRecordInterface $slotRecord,
        private readonly DeploymentProfile $deploymentProfile,
        private readonly string $jobScript = __DIR__ . '/../../../../bin/worker-media-job.php',
        private readonly string $phpBinary = PHP_BINARY,
        private readonly mixed $childOutput = null,
        private readonly float $pendingCadenceSeconds = 0.25,
        private readonly float $authorityCadenceSeconds = 1.0,
        private readonly float $downloadQuietSeconds = self::DOWNLOAD_QUIET_SECONDS,
        private readonly float $downloadHoldSeconds = self::DOWNLOAD_HOLD_SECONDS,
        private readonly float $queueSilenceSeconds = self::QUEUE_SILENCE_SECONDS,
    ) {}

    /** @param Closure():void|null $ready */
    public function runUntilSignalled(?Closure $ready = null): void
    {
        StopSignals::observe(function (Closure $stopRequested) use ($ready): void {
            $this->run($stopRequested, $ready);
        });
    }

    /** @param Closure():bool $stopRequested @param Closure():void|null $ready */
    public function run(Closure $stopRequested, ?Closure $ready = null): void
    {
        try {
            $this->prepare();
            if ($this->shouldStop($stopRequested)) {
                return;
            }
            $ready?->__invoke();
            while (!$this->shouldStop($stopRequested)) {
                $this->step($stopRequested);
                usleep((int) (self::REAP_INTERVAL_SECONDS * 1e6));
            }
        } finally {
            // Admission is already closed: no replacement may launch after this point.
            $this->drain();
        }
    }

    /**
     * Checks authority and every connection to runtime state, and removes the slot records an
     * earlier launch left; readiness is possible only after this.
     */
    public function prepare(): void
    {
        $this->authority->assertActive();
        $this->slotRecord->removeOtherLaunches();
        $this->video->pending(1);
        $this->audio->pending(1);
        $this->discMenus->pending(1);
        $this->pages->pending(1);
        if ($this->runsDownloads()) {
            $this->downloads->claimable(1);
        }
    }

    /** @param Closure():bool $stopRequested */
    public function step(Closure $stopRequested): float
    {
        $this->encoders?->advance();
        $now = hrtime(true) / 1e9;
        $busySlots = $this->busySlots();
        $this->reap(true);
        if ($now >= $this->nextAuthorityCheck) {
            $this->authority->assertActive();
            $this->nextAuthorityCheck = $now + $this->authorityCadenceSeconds;
        }
        $this->readSlotChannels();
        // A park read in this step frees its slot for a waiting child, which then no longer counts as parked.
        $this->grantWaitingSlots();
        $this->endParkedBeyondCap();
        if ($this->admitting) {
            $this->admitAnswered($now, $busySlots, $stopRequested);
        }
        $this->holdDownloads($now);
        $this->syncSlotRecord($now);

        return $now + self::REAP_INTERVAL_SECONDS;
    }

    public function closeAdmission(): void
    {
        $this->admitting = false;
        foreach ($this->children as $key => $child) {
            if ($child['kind'] === 'download') {
                proc_terminate($child['process'], SIGTERM);
                $this->children[$key]['yielding'] = true;
            }
        }
    }

    public function holdsDescendants(): bool
    {
        return $this->children !== [];
    }

    /** Download work waits until the start-up published the download encoders; each step advances their qualification unless a live start holds download work. */
    public function awaitDownloadEncoders(WorkerEncoderStartup $encoders): void
    {
        $this->encoders = $encoders;
    }

    /** @param Closure():bool $stopRequested */
    private function admitAnswered(float $now, int $busySlots, Closure $stopRequested): void
    {
        try {
            if ($this->admit($now, $busySlots, $stopRequested)) {
                $this->unansweredSince = null;
            }
        } catch (\Throwable $error) {
            if (!UnansweredQuery::caused($error)) {
                throw $error;
            }
            $ended = hrtime(true) / 1e9;
            if ($this->unansweredSince !== null && $ended - $this->unansweredSince >= $this->queueSilenceSeconds) {
                throw new MediaQueuesSilent($ended - $this->unansweredSince, $error);
            }
            $this->nextPendingQuery = $ended + $this->authorityCadenceSeconds;
            if ($this->unansweredSince === null) {
                $this->unansweredSince = $now;
                self::report(['event' => 'worker_media_queue_unanswered', 'exceptionClass' => $error::class, 'sourceFile' => basename($error->getFile()), 'sourceLine' => $error->getLine()]);
            }
        }
    }

    /** @param array<string, mixed> $record */
    private static function report(array $record): void
    {
        fwrite(STDERR, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param Closure():bool $stopRequested
     * @return bool whether the database was asked
     */
    private function admit(float $now, int $busySlots, Closure $stopRequested): bool
    {
        $videoSlotFree = $this->admissibleSlot('video') !== null;
        $audioSlotFree = $this->admissibleSlot('audio') !== null;
        $pageSlotFree = $this->admissibleSlot('page') !== null;
        // A slot freeing - a child exiting or a parked menu giving its slot back - is the
        // event that admits work; the next query is immediate, not on the cadence.
        if ($this->busySlots() < $busySlots) {
            $this->nextPendingQuery = 0.0;
        }
        // Running download children keep the live queries on their cadence: live work takes their slots.
        $downloading = $this->downloadChildren() !== [];
        $pendingDue = ($videoSlotFree || $audioSlotFree || $pageSlotFree || $downloading) && $now >= $this->nextPendingQuery;
        if ($pendingDue) {
            $this->nextPendingQuery = $now + $this->pendingCadenceSeconds;
        }
        if ($pendingDue && $now >= $this->nextCleanup) {
            $this->pages->removeAbandoned();
            $this->audio->removeAbandoned();
            $this->nextCleanup = $now + self::CLEANUP_SECONDS;
        }
        $videoDue = $pendingDue && ($videoSlotFree || $downloading);
        $videos = $videoDue ? $this->video->pending(100) : [];
        $menus = $videoDue && $this->runsDiscMenus() ? $this->discMenus->pending(100) : [];
        $audios = $pendingDue && $audioSlotFree ? $this->audio->pending(100) : [];
        $pages = $pendingDue && $pageSlotFree ? $this->pages->pending(1) : [];
        $waiting = $videoDue ? $this->liveWorkWaiting($videos, $menus) : 0;
        if ($videoDue) {
            $this->trackStarts($videos, $now);
        }
        if ($waiting > 0) {
            $this->liveWorkWaitedAt = $now;
            $this->yieldDownloads($waiting - count($this->admissibleSlots('video')), DownloadYieldReason::LivePlayback);
        }
        foreach ($pages as $page) {
            $this->launch('page', $page->batch->key(), null, $stopRequested);
        }
        // Interleave the queues so shared slots admit every kind under backlog.
        for ($index = 0; $index < max(count($videos), count($menus), count($audios)); ++$index) {
            if ($this->shouldStop($stopRequested)) {
                return $pendingDue;
            }
            // A claim outlives the child that had it, and a new child would only find it and end.
            if (isset($videos[$index]) && !$videos[$index]->ownershipLive) {
                $this->launch('video', $videos[$index]->jobId->toString(), $videos[$index]->sessionId->toString(), $stopRequested);
            }
            if (isset($menus[$index])) {
                $this->launch('disc-menu', $menus[$index]->toString(), null, $stopRequested);
            }
            if (isset($audios[$index]) && $this->mayTakeAudioSlot($audios[$index]->input)) {
                $this->launch('audio', $audios[$index]->key, null, $stopRequested);
            }
        }
        if ($videoDue && $waiting === 0 && $this->runsDownloads() && $now - $this->liveWorkWaitedAt >= $this->downloadQuietSeconds) {
            $this->admitDownloads($stopRequested);
        }

        return $pendingDue;
    }

    private function mayTakeAudioSlot(AudioRenditionInput $input): bool
    {
        return !$input->isLongConversion()
            || count($this->admissibleSlots('audio')) > 1
            || count($this->deploymentProfile->mediaClientIds('audio')) === 1;
    }

    /**
     * Live video jobs and disc menus that wait for a video slot: pending rows no child of this
     * runner works on and no worker owns, and disc menu children that asked for a slot again.
     *
     * @param list<TranscodeRuntimeSnapshot> $videos
     * @param list<Uuid> $menus
     */
    private function liveWorkWaiting(array $videos, array $menus): int
    {
        $jobs = array_filter($videos, fn (TranscodeRuntimeSnapshot $job): bool => !$job->ownershipLive && !isset($this->children['video:' . $job->jobId->toString()]));
        $sessions = array_filter($menus, fn (Uuid $session): bool => !isset($this->children['disc-menu:' . $session->toString()]));
        $asking = array_filter($this->children, static fn (array $child): bool => $child['waiting']);

        return count($jobs) + count($sessions) + count($asking);
    }

    /**
     * Tells download children to give their slots back, the latest launched first, until the given
     * number of slots is on its way back, counting children told before. The estimate reason
     * passes over children that run estimates.
     */
    private function yieldDownloads(int $slots, DownloadYieldReason $reason): void
    {
        $children = $this->downloadChildren();
        $yielding = count(array_filter($children, static fn (array $child): bool => $child['yielding']));
        $candidates = array_filter(
            array_reverse($children),
            static fn (array $child): bool => !$child['yielding'] && !($reason === DownloadYieldReason::Estimate && $child['estimate']),
        );
        foreach (array_slice(array_keys($candidates), 0, max(0, $slots - $yielding)) as $key) {
            // A child whose channel is gone exits on its own and is reaped.
            @fwrite($this->children[$key]['channel'], sprintf("%s %s\n", self::YIELD, $reason->value));
            $this->children[$key]['yielding'] = true;
        }
    }

    /** @param list<TranscodeRuntimeSnapshot> $videos */
    private function trackStarts(array $videos, float $now): void
    {
        $starts = [];
        foreach ($videos as $job) {
            $id = $job->jobId->toString();
            if (in_array($job->outcome, ['pending', 'accepted'], true)) {
                $starts[$id] = $this->starts[$id] ?? $now;
            }
        }
        $this->starts = $starts;
    }

    /**
     * Tells each download child that is not yielding to hold its work while the latest start is
     * within the hold bound, and to end the hold once it is not. A new start tells the held children
     * again, which restarts the bound each child keeps on its own.
     */
    private function holdDownloads(float $now): void
    {
        $latest = $this->starts === [] ? null : max($this->starts);
        $holding = $latest !== null && $now - $latest < $this->downloadHoldSeconds ? $latest : null;
        $this->encoders?->hold($holding !== null);
        foreach ($this->downloadChildren() as $key => $child) {
            if ($child['yielding'] || $child['channel'] === null || $child['held'] === $holding) {
                continue;
            }
            // A child whose channel is gone exits on its own and is reaped.
            @fwrite($child['channel'], ($holding === null ? self::RELEASE : self::HOLD) . "\n");
            $this->children[$key]['held'] = $holding;
        }
    }

    /**
     * Launches the download work items the free video slots and the download slot limit allow, in
     * the source's order, once the download encoders are published. An estimate that finds the
     * limit full takes the slot of a download that runs no estimate.
     *
     * @param Closure():bool $stopRequested
     */
    private function admitDownloads(Closure $stopRequested): void
    {
        if ($this->encoders?->downloadsQualified() === false) {
            return;
        }
        $limit = $this->downloads->slotLimit(count($this->deploymentProfile->mediaClientIds('video')));
        $running = count($this->downloadChildren());
        if ($running === 0 && $limit === 0) {
            return;
        }
        $slotFree = $this->admissibleSlot('download') !== null;
        $estimateMayTakeASlot = $running >= $limit;
        if (!$slotFree && !$estimateMayTakeASlot) {
            return;
        }
        $items = array_filter(
            $this->downloads->claimable($limit + 1),
            fn (DownloadWorkItem $item): bool => !isset($this->children['download:' . $item->key]),
        );
        foreach ($items as $item) {
            if (count($this->downloadChildren()) >= $limit) {
                if ($item->estimate) {
                    $this->yieldDownloads(1, DownloadYieldReason::Estimate);
                }

                return;
            }
            if ($this->shouldStop($stopRequested) || $this->admissibleSlot('download') === null) {
                return;
            }
            $this->launch('download', $item->key, null, $stopRequested, $item->estimate);
        }
    }

    /** @return array<string, Child> */
    private function downloadChildren(): array
    {
        return array_filter($this->children, static fn (array $child): bool => $child['kind'] === 'download');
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

    private function runsDownloads(): bool
    {
        return !$this->deploymentProfile->isRemux();
    }

    /**
     * @param ?string $session the session a video job's admission named
     * @param Closure():bool $stopRequested
     */
    private function launch(string $kind, string $key, ?string $session, Closure $stopRequested, bool $estimate = false): void
    {
        $childKey = $kind . ':' . $key;
        if (isset($this->children[$childKey]) || ($this->deferred[$childKey]['until'] ?? 0.0) > hrtime(true) / 1e9) {
            return;
        }
        $slot = $this->admissibleSlot($kind);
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
        if ($kind === 'disc-menu' || $kind === 'download') {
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
        $this->children[$childKey] = [
            'process' => $process,
            'kind' => $kind,
            'key' => $key,
            'session' => $session,
            'launchedAt' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
            'slot' => $slot,
            'generation' => $generation,
            'channel' => $channel,
            'buffer' => '',
            'waiting' => false,
            'parked' => null,
            'estimate' => $estimate,
            'yielding' => false,
            'held' => null,
        ];
        $this->recordStale = true;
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
     * grammar closes the channel; the child then fails its session on its own. A download child's
     * channel carries only the runner's lines.
     */
    private function readSlotChannels(): void
    {
        foreach ($this->children as $key => $child) {
            $channel = $child['channel'];
            if ($channel === null || $child['kind'] !== 'disc-menu') {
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
                    $this->children[$key]['parked'] = $this->parks++;
                    $this->children[$key]['slot'] = null;
                    $this->children[$key]['generation'] = null;
                    $this->children[$key]['waiting'] = false;
                    $this->recordStale = true;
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

    /**
     * Children without a slot still hold their pooled connections, so beyond the cap the
     * longest-parked ones are told to end and their channels close. A closed channel takes a child
     * out of the parked count, but the child fails its session and exits later; until it is
     * reaped it counts in withheldVideoSlots().
     */
    private function endParkedBeyondCap(): void
    {
        $parked = array_filter(
            array_map(static fn (array $child): ?int => $child['channel'] === null ? null : $child['parked'], $this->children),
            is_int(...),
        );
        asort($parked);
        $beyondCap = max(0, count($parked) - MediaSlotBounds::PARKED_DISC_MENUS);
        foreach (array_slice(array_keys($parked), 0, $beyondCap) as $key) {
            // A failed write closes the channel all the same; the child then fails on its end of file.
            @fwrite($this->children[$key]['channel'], self::END . "\n");
            $this->closeChannel($key);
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
            $this->children[$key]['generation'] = $generation;
            $this->children[$key]['waiting'] = false;
            $this->children[$key]['parked'] = null;
            $this->recordStale = true;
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
        return $this->freeSlots($kind)[0] ?? null;
    }

    /** A free slot a new job of the kind may take: the video slots withheld for children without a slot are not offered. */
    private function admissibleSlot(string $kind): ?string
    {
        return $this->admissibleSlots($kind)[0] ?? null;
    }

    /** @return list<string> */
    private function admissibleSlots(string $kind): array
    {
        $withheld = self::slotKind($kind) === 'video' ? $this->withheldVideoSlots() : 0;

        return array_slice($this->freeSlots($kind), $withheld);
    }

    /** @return list<string> */
    private function freeSlots(string $kind): array
    {
        $held = array_filter(array_column($this->children, 'slot'), is_string(...));

        return array_diff($this->deploymentProfile->mediaClientIds(self::slotKind($kind)), $held) |> array_values(...);
    }

    /**
     * Video slots kept from new jobs: every live child without a slot, ended or not, holds a disc
     * menu job's pooled connections, and the slot bounds reserve them for the cap's children only.
     * A video job's connections on the withheld slot cover the fewer of each child beyond it.
     */
    private function withheldVideoSlots(): int
    {
        return array_filter(array_column($this->children, 'slot'), is_null(...))
            |> count(...)
            |> self::withheldVideoSlotsFor(...);
    }

    /** The video slots withheld while the given number of live children hold none; the web side's slot count derives the same. */
    public static function withheldVideoSlotsFor(int $slotless): int
    {
        return max(0, $slotless - MediaSlotBounds::PARKED_DISC_MENUS);
    }

    /**
     * Slots held by live children and withheld for children without one; a drop means a slot
     * became free for a new job.
     */
    private function busySlots(): int
    {
        $held = array_filter(array_column($this->children, 'slot'), is_string(...));

        return count($held) + $this->withheldVideoSlots();
    }

    /** The slot kind a job kind runs on: a disc menu session and download work encode video, and the other kinds have slots of their own. */
    public static function slotKind(string $kind): string
    {
        return in_array($kind, ['disc-menu', 'download'], true) ? 'video' : $kind;
    }

    private function reap(bool $requireSuccess): void
    {
        $failed = false;
        $now = hrtime(true) / 1e9;
        $this->deferred = array_filter($this->deferred, static fn (array $deferral): bool => $deferral['until'] + self::DEFERRAL_MEMORY_SECONDS > $now);
        foreach ($this->children as $key => $child) {
            $status = proc_get_status($child['process']);
            if ($status['running']) {
                continue;
            }
            $exit = $status['exitcode'];
            $signalled = $status['signaled'];
            $deferred = !$signalled && $exit === self::DEFERRED_EXIT;
            if ($deferred) {
                $times = $this->deferred[$key]['times'] ?? 0;
                $this->deferred[$key] = ['until' => $now + (self::DEFERRAL_PAUSES[$times] ?? self::DEFERRAL_PAUSES[array_key_last(self::DEFERRAL_PAUSES)]), 'times' => $times + 1];
            }
            if ($requireSuccess && ($signalled || $exit !== 0)) {
                self::report([
                    'event' => $deferred ? 'worker_media_child_deferred' : 'worker_media_child_exit',
                    'kind' => $child['kind'],
                    'exitCode' => $exit,
                    'signalled' => $signalled,
                    'signal' => $status['termsig'],
                ]);
            }
            $this->closeChannel($key);
            proc_close($child['process']);
            unset($this->children[$key]);
            $this->recordStale = true;
            $failed = $failed || $signalled || ($exit !== 0 && !$deferred);
        }
        if ($requireSuccess && $failed) {
            throw new \RuntimeException('Media child exited unexpectedly; deployment containment is required.');
        }
    }

    public function drain(): void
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
        // One try, whenever the last one was: rows a failed write leaves stop counting once the lease expires.
        $this->syncSlotRecord(INF);
    }

    /**
     * Writes the children to the slot record when they changed since its last write. A write the
     * database did not take keeps the record stale for a retry one authority cadence later; only a
     * constraint violation, a defect, throws.
     */
    private function syncSlotRecord(float $now): void
    {
        if (!$this->recordStale || $now < $this->recordRetryAt) {
            return;
        }
        $this->recordStale = !$this->slotRecord->sync($this->slotHolders());
        if ($this->recordStale) {
            $this->recordRetryAt = $now + $this->authorityCadenceSeconds;
        }
    }

    /** @return list<MediaSlotHolder> */
    private function slotHolders(): array
    {
        return array_map(
            static fn (array $child): MediaSlotHolder => new MediaSlotHolder($child['kind'], $child['key'], $child['session'], $child['slot'], $child['generation'], $child['launchedAt']),
            $this->children,
        ) |> array_values(...);
    }
}
