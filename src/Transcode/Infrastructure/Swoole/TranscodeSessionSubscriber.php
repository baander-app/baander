<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Swoole;

use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\QoL\Application\Port\StreamAdmissionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Doctrine\Platform\UnansweredQuery;
use App\Shared\Infrastructure\Swoole\Async;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\TranscodeExecutionClaim;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeLoopStarterInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\JobOutput;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\CopyAudioConversion;
use App\Transcode\Infrastructure\FFmpeg\CopySourceTiming;
use App\Transcode\Infrastructure\FFmpeg\EncodePresentationIdentity;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentation;
use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use App\Transcode\Infrastructure\Transcode\SubtitleBurnInResolver;
use App\Shared\Domain\Model\PublicId;

/** Executes one durable video claim in a dedicated media child. */
final class TranscodeSessionSubscriber implements TranscodeLoopStarterInterface
{
    private const int LEASE_SECONDS = 15;
    /** How often a failure is recorded again after a control revision refused its fenced write. */
    private const int FAILURE_RECORD_ATTEMPTS = 3;
    /** The lead throttle stops a producer this far ahead of the playhead and resumes it at the lower mark. */
    public const float PAUSE_LEAD_SECONDS = 72.0;
    public const float RESUME_LEAD_SECONDS = 36.0;
    /**
     * What a running generation at a cursor past zero publishes beyond the cursor before it is first
     * offered: the player buffers this much before it plays a restored encoded cursor, and hls.js reads
     * a growing playlist again only a target duration after its first read, so a generation offered
     * with less keeps the player waiting for that second read.
     */
    private const float READY_RUNWAY_SECONDS = 6.0;
    /** How far short of the runway's end the published media may stop, as the player measures it. */
    private const float READY_RUNWAY_TOLERANCE_SECONDS = 0.05;
    /**
     * The longest gap between source video packets the local coverage check accepts. A generation
     * started on a covered segment therefore shows its first frame within this time of its start, so
     * it starts on the cursor's own segment only when the cursor lies at least this far into it.
     */
    private const float LOCAL_FRAME_GAP_SECONDS = 1.0;

    /** @param Closure(): SegmentEncoder $segmentEncoder resolved lazily so copy sessions never build an encoder */
    public function __construct(
        private readonly MediaExecutionPolicy $executionPolicy,
        private readonly TranscodeJobPortInterface $jobPort,
        private readonly TranscodeSessionPortInterface $sessionPort,
        private readonly TranscodeStoragePortInterface $storage,
        private readonly TranscodeProcessPool $processPool,
        private readonly Closure $segmentEncoder,
        private readonly VideoPortInterface $videos,
        private readonly LoggerInterface $logger,
        private readonly TranscodeExecutionOwnershipPort $ownership,
        private readonly TranscodeExecutionOwnershipPort $controlOwnership,
        private readonly TranscodeStreamManager $streamManager,
        private readonly AacImplementationProbe $aacProbe,
        private readonly LoopLockRenewalTimerInterface $renewalTimer = new SwooleLoopLockRenewalTimer(),
        private readonly ?StreamAdmissionPortInterface $admission = null,
        private readonly ?SubtitleBurnInResolver $subtitleBurnIn = null,
        private readonly SourceFileDigest $sourceDigest = new SourceFileDigest(),
    ) {
    }

    public function run(TranscodeExecutionClaim $claim, callable $stopRequested): void
    {
        $selection = $claim->runtime->desired->presentationSelection;
        $copy = $selection?->mode === 'copy';
        try {
            $this->executionPolicy->assertAllowed($copy ? MediaOperation::VideoStreamCopy : MediaOperation::VideoEncode);
        } catch (MediaEncodingProhibitedException $refusal) {
            $this->ownership->observe($claim, 'failed', error: $refusal->getMessage());
            $this->ownership->release($claim);
            return;
        }
        $jobId = $claim->runtime->jobId;
        // Renewal uses a dedicated connection, never the aggregate connection.
        $local = new TranscodeLoopOwnership(fn(int $seconds): bool => $this->controlOwnership->renew($claim, $seconds));
        $timer = null;
        $admitted = false;
        $hardware = false;
        $targetBitrate = 0;
        $job = null;
        $probe = null;
        $copyTiming = null;
        $duration = 0.0;
        $hasAudio = false;
        $convertsAudio = false;
        $copyFrames = [];
        $targetDuration = 7.0;
        $startTime = 0.0;
        $tier = null;
        $active = $claim;
        $nativeFailure = null;
        $verifyMs = null;
        $keyframeListingMs = null;
        $workerStartedAt = hrtime(true);
        try {
            if (!$this->processPool->isRunning() || $stopRequested() || !$local->renew(self::LEASE_SECONDS)) {
                return;
            }
            $timer = $this->startRenewal($local, $claim, $stopRequested);
            $active = $this->refresh($claim, $local, $stopRequested);
            if ($active->runtime->desired->status === 'cancelled') {
                $this->ownership->observe($active, 'cancelled');
                return;
            }
            $job = $this->answered(fn(): ?TranscodeJob => $this->jobPort->findByUuid($jobId), $local, $stopRequested);
            if ($job === null) {
                throw new RuntimeException('Transcode job not found.');
            }
            $tier = $copy ? 'copy' : $job->getQualityTier();
            if (!$copy) {
                $video = $this->answered(fn() => $this->videos->findByUuid($job->getVideoId()), $local, $stopRequested);
                $turned = ($video?->getProbe()['rotation'] ?? null) !== null;
                $encoder = $this->encoder()->forSource($selection?->selectedSubtitleKey !== null, $turned);
                $hardware = $encoder->getEncoderProfile()->isHardware();
                $targetBitrate = $encoder->encodedTier($tier)->videoBitrate;
                $sourceHeight = $video?->getHeight() ?? $tier->height;
                $this->admission?->admit($jobId, $tier->name, $targetBitrate, $sourceHeight, $hardware);
                $admitted = true;
            }
            $claimToAdmissionMs = self::elapsedMilliseconds($workerStartedAt, hrtime(true));
            // Pool, control timer and the execution services are initialized now.
            while (!$this->answered(fn(): bool => $this->ownership->observe($active, 'accepted'), $local, $stopRequested)) {
                $latest = $this->refresh($active, $local, $stopRequested);
                if ($latest->runtime->desired->status === 'cancelled') {
                    $active = $latest;
                    $this->ownership->observe($active, 'cancelled');
                    return;
                }
                if (
                    $latest->runtime->desiredRevision === $active->runtime->desiredRevision
                    && $latest->runtime->generation === $active->runtime->generation
                ) {
                    return;
                }
                $active = $latest;
            }
            $claimToAcceptedMs = self::elapsedMilliseconds($workerStartedAt, hrtime(true));
            $video = $this->answered(fn(): VideoSourceMetadata => $this->source($job->getVideoId()), $local, $stopRequested);
            $source = VideoSourceInput::of($video);
            if ($source->isDvdTitle() && $copy) {
                throw new RuntimeException('A DVD title is always encoded, never copied.');
            }
            if ($selection !== null && $selection->sourceHash !== $video->hash) {
                throw new RuntimeException('The admitted video source identity changed.');
            }
            $subtitle = $selection?->selectedSubtitleKey === null ? null : $this->subtitleBurnIn?->resolve(
                PublicId::fromString($video->publicId), LibraryReadScope::unrestricted(),
                $selection->selectedSubtitleKey, $selection->subtitleRevision, $selection->subtitleOffsetMs,
            );
            if ($selection?->selectedSubtitleKey !== null && $subtitle === null) {
                throw new RuntimeException('The admitted subtitle is unavailable.');
            }
            if ($copy) {
                if (
                    $job->getPresentationSelection()?->canonicalKey() !== $selection->canonicalKey()
                    || $video->hash !== $selection->sourceHash
                ) {
                    throw new RuntimeException('The admitted copy source identity changed.');
                }
                // A Blu-ray title has no content digest to compare: its source hash names the revision
                // of the disc's confirmed title table, which resolving the source matched against the
                // latest scan above. Its copy, like its encode, starts without reading the disc first.
                if (!$source->isDisc()) {
                    // The listing reads the whole file as the digest does. Beside it, both take the file's
                    // pages from one reading of the disk; nothing uses the listing before the digest matched.
                    $listing = $this->processPool->probeCopyKeyframes($job, $source, $selection->videoStreamIndex, $active->runtime->generation);
                    $verifyStartedAt = hrtime(true);
                    $active = $this->verifySource($source->path, $selection->sourceHash, $active, $local, $stopRequested);
                    if ($active->runtime->desired->status === 'cancelled') {
                        $this->ownership->observe($active, 'cancelled');
                        return;
                    }
                    $verifyMs = self::elapsedMilliseconds($verifyStartedAt, hrtime(true));
                    // Read before the probe is submitted: the deployment runs one helper at a time.
                    $keyframeListingStartedAt = hrtime(true);
                    $copyFrames = $this->awaitKeyframes($listing, $active, $local, $stopRequested);
                    $keyframeListingMs = self::elapsedMilliseconds($keyframeListingStartedAt, hrtime(true));
                }
            }
            $probeStartedAt = hrtime(true);
            $key = $this->processPool->probeVideo($job, $source, $active->runtime->generation);
            $deadline = hrtime(true) + 65_000_000_000;
            do {
                $active = $this->refresh($active, $local, $stopRequested);
                if ($active->runtime->desired->status === 'cancelled') {
                    $this->ownership->observe($active, 'cancelled');
                    return;
                }
                $result = $this->processPool->readResult($key);
                if ($result !== null) {
                    if ($result['status'] !== 'ok') {
                        throw new RuntimeException('Video probe helper failed: ' . $result['data']);
                    }
                    $rawProbe = json_decode($result['data'], true, 512, JSON_THROW_ON_ERROR);
                    $probe = VideoProbeResult::fromProbeOutput($rawProbe)->withSelectedAudioStream($selection?->audioStreamIndex);
                    // A Blu-ray title is timed by its playlist, and its audio, never AAC, is converted unless
                    // the destination passes it through.
                    $copyTiming = $copy
                        ? CopySourceTiming::fromProbe($rawProbe, $selection, self::statedDuration($video), $source->isDisc())
                        : null;
                    $duration = $copyTiming === null ? self::sourceDuration($video, $probe) : $copyTiming->duration;
                    $hasAudio = $copy ? $selection->audioStreamIndex !== null : $probe->hasAudio();
                    $convertsAudio = $copy && $hasAudio && !$selection->audioPassthrough && $probe->selectedAudioStream()?->codec !== 'aac';
                    break;
                }
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('Video probe timed out.');
                }
                Async::sleep(0.1);
            } while (true);
            $probeMs = self::elapsedMilliseconds($probeStartedAt, hrtime(true));
            if ($convertsAudio) {
                // The audio is encoded in the copy's video slot, as an encode's audio is.
                $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
            }
            $active = $this->refresh($active, $local, $stopRequested);
            if ($copyTiming !== null && $source->keyframeGap !== null) {
                // A Blu-ray title's EP map bounds the time between its keyframes, and its entry points
                // place a seek; the title is not read through to list them.
                $targetDuration = $copyTiming->targetDurationForGap($source->keyframeGap);
            } elseif ($copyTiming !== null) {
                if ($source->isDisc()) {
                    $keyframeListingStartedAt = hrtime(true);
                    $listing = $this->processPool->probeCopyKeyframes($job, $source, $selection->videoStreamIndex, $active->runtime->generation);
                    $copyFrames = $this->awaitKeyframes($listing, $active, $local, $stopRequested);
                    $keyframeListingMs = self::elapsedMilliseconds($keyframeListingStartedAt, hrtime(true));
                }
                $targetDuration = $copyTiming->targetDuration($copyFrames);
            }
            $total = (int) ceil($duration / SegmentEncoder::getSegmentDuration());
            $generation = null;
            $start = 0;
            $output = null;
            $paused = false;
            $throttled = false;
            $ready = false;
            $finished = false;
            // Segments of the sealed completed generation, or null until the generation is sealed.
            $sealedSegments = null;
            $appliedRevision = 0;
            $seen = [];
            $publication = null;
            $nativeClockCaptured = false;
            $attemptStartedAt = null;
            $firstPublicationMs = null;
            $firstCoverageMs = null;
            $firstCoverageRevision = null;
            while (true) {
                try {
                    $latest = $this->refresh($active, $local, $stopRequested);
                    if ($latest->runtime->desired->status === 'cancelled') {
                        $this->streamManager->stopStream($jobId);
                        $active = $latest;
                        $this->ownership->observe($active, 'cancelled');
                        return;
                    }
                    $playbackSegment = min(
                        max(0, $total - 1),
                        (int) floor($latest->runtime->desired->position / SegmentEncoder::getSegmentDuration()),
                    );
                    if ($generation !== $latest->runtime->generation) {
                        $restartStartedAt = hrtime(true);
                        if ($selection?->selectedSubtitleKey !== null) {
                            $subtitle = $this->subtitleBurnIn?->resolve(
                                PublicId::fromString($video->publicId), LibraryReadScope::unrestricted(),
                                $selection->selectedSubtitleKey, $selection->subtitleRevision, $selection->subtitleOffsetMs,
                            ) ?? throw new RuntimeException('The admitted subtitle is unavailable.');
                        }
                        $subtitleResolvedAt = hrtime(true);
                        // Reap the captured process before advancing the write fence.
                        $this->streamManager->stopStream($jobId);
                        $this->processPool->shutdown();
                        $reapedAt = hrtime(true);
                        $active = $latest;
                        $scoped = $this->storage->forGeneration(
                            $job->getVideoId(),
                            $tier,
                            $active->runtime->generation,
                            $job->getId(),
                        );
                        $output = $scoped->resolveJobDirectory($job->getVideoId(), $tier);
                        $this->assertCurrent($active, $local, $stopRequested);
                        if (!is_dir($output) && !mkdir($output, 0755, true) && !is_dir($output)) {
                            throw new RuntimeException('Unable to create generation directory.');
                        }
                        $start = $copy ? 0 : max(0, $playbackSegment - 3);
                        $intoSegment = $active->runtime->desired->position - $playbackSegment * SegmentEncoder::getSegmentDuration();
                        $candidate = max(0, $intoSegment >= self::LOCAL_FRAME_GAP_SECONDS ? $playbackSegment : $playbackSegment - 1);
                        // An average frame rate cannot rule out a locally held frame. A DVD title
                        // names no video end, but its packets are listed as a file's are.
                        if (
                            !$copy && $candidate > $start && ($probe->videoEnd !== null || $source->isDvdTitle())
                            && $probe->framerate >= 1.0
                            && $this->hasLocalVideoCoverage(
                                $job, $source, $probe, $candidate * SegmentEncoder::getSegmentDuration(),
                                $active, $local, $stopRequested,
                            )
                        ) {
                            $start = $candidate;
                        }
                        $sourceBoundary = $copyTiming === null ? 0.0 : $copyTiming->origin;
                        $sourceOffset = null;
                        if ($copyTiming !== null && $active->runtime->desired->position > 0 && $source->entersByOffset()) {
                            $entry = $source->blurayEntryBefore($active->runtime->desired->position);
                            if ($entry !== null) {
                                $sourceBoundary = $this->entryKeyframe(
                                    $job, $source, $selection->videoStreamIndex, $entry['offset'], $copyTiming,
                                    $active->runtime->desired->position, $active, $local, $stopRequested,
                                );
                                $sourceOffset = $entry['offset'];
                            }
                        } elseif ($copyTiming !== null && $active->runtime->desired->position > 0) {
                            $sourceBoundary = $copyTiming->boundary($copyFrames, $active->runtime->desired->position);
                        }
                        $startTime = $copyTiming === null ? $start * SegmentEncoder::getSegmentDuration() : $sourceBoundary - $copyTiming->origin;
                        // Audio kept for passthrough is never padded: the conversion would decode it.
                        $audioConverted = $convertsAudio
                            || ($selection?->audioPassthrough !== true && $this->convertsLateAudio($copyTiming, $hasAudio, $sourceBoundary, $job));
                        $actualSelection = $copy ? $selection : ($selection === null ? null : EncodePresentationIdentity::derive(
                            $source,
                            $video->hash,
                            $probe,
                            $tier,
                            $active->runtime->desired->audioProfile,
                            $active->runtime->desired->audioLanguages,
                            $this->encoder(),
                            $selection->audioOffsetMs,
                            $subtitle['burnIn'] ?? null,
                            $selection->selectedSubtitleKey,
                            $selection->subtitleRevision,
                        ));
                        $jobOutput = $this->jobOutput($active, $probe, $tier, $audioConverted);
                        $this->writeMetadata(
                            $output,
                            $active,
                            $probe,
                            $jobOutput,
                            $startTime,
                            $duration,
                            $targetDuration,
                            $actualSelection,
                            $source->path,
                            $audioConverted,
                        );
                        $estimated = (int) ceil(($duration - $startTime) / SegmentEncoder::getSegmentDuration());
                        $this->persist($active, function (TranscodeJob $fresh) use ($output, $probe, $jobOutput, $estimated): void {
                            $state = $fresh->getState();
                            $state->outputDirectory = $output;
                            $state->segmentMap = [];
                            $state->audioSegmentMap = [];
                            $state->completedSegments = 0;
                            $state->initSegmentPath = null;
                            if ($fresh->getStatus() === TranscodeStatus::Completed) {
                                $state->status = TranscodeStatus::InProgress;
                            }
                            if ($fresh->getStatus() === TranscodeStatus::Pending) {
                                $fresh->markInProgress();
                            }
                            $fresh->updateProbeData($probe->jsonSerialize());
                            $fresh->describeOutput($jobOutput);
                            $fresh->setTotalSegments($estimated);
                        });
                        $filters = $copy ? '' : $this->encoder()->forSource($subtitle !== null, $probe->isTurned())->buildVideoFilters($probe, $tier);
                        $audioFilters = $copy ? '' : $this->encoder()->buildAudioFiltersForProfile(
                            $probe,
                            $active->runtime->desired->audioProfile,
                        );
                        $copyAudio = $audioConverted ? CopyAudioConversion::of(
                            $probe,
                            $active->runtime->desired->audioProfile,
                            $active->runtime->desired->aacImplementation,
                        ) : null;
                        $this->assertCurrent($active, $local, $stopRequested);
                        $sourceAudioCodec = $probe->selectedAudioStream()?->codec;
                        $this->assertAacImplementationAvailable(
                            $active->runtime->desired,
                            $copy && !$audioConverted,
                            $hasAudio,
                            $sourceAudioCodec,
                        );
                        $this->streamManager->startStream(
                            $job,
                            $source,
                            $tier,
                            $filters,
                            $start,
                            $output,
                            $active->runtime->desired->audioProfile,
                            $audioFilters,
                            $active->runtime->generation,
                            $hasAudio,
                            $probe->framerate,
                            $probe->sourceTimestampOrigin,
                            audioStreamOrdinal: $probe->selectedAudioStreamOrdinal() ?? 0,
                            presentationSelection: $copy ? $selection : null,
                            sourceBoundary: $sourceBoundary,
                            sourceDuration: $probe->videoEnd ?? 0.0,
                            aacImplementation: $active->runtime->desired->aacImplementation,
                            sourceAudioCodec: $sourceAudioCodec,
                            audioOffsetMs: $selection->audioOffsetMs ?? 0,
                            subtitleBurnIn: $subtitle['burnIn'] ?? null,
                            copyVideoCodec: $copyTiming->videoCodec ?? 'h264',
                            copyAudioConversion: $copyAudio,
                            sourceOffset: $sourceOffset,
                            sourceStartTime: $probe->containerStartTime,
                            sourceFrame: $probe->frame(),
                        );
                        $this->assertCurrent($active, $local, $stopRequested);
                        $firstAttempt = $generation === null;
                        $generation = $active->runtime->generation;
                        $attemptStartedAt = hrtime(true);
                        if ($firstAttempt) {
                            $this->logger->info('Video execution started', [
                                'jobId' => $jobId->toString(),
                                'generation' => $generation,
                                'mode' => $copy ? 'copy' : 'encode',
                                'claimToAcceptedMs' => $claimToAcceptedMs,
                                'verifyMs' => $verifyMs,
                                'probeMs' => $probeMs,
                                'keyframeListingMs' => $keyframeListingMs,
                                'prepareAndSpawnMs' => self::elapsedMilliseconds($reapedAt, $attemptStartedAt),
                                'claimToSpawnMs' => self::elapsedMilliseconds($workerStartedAt, $attemptStartedAt),
                            ]);
                        }
                        $this->logger->debug('Video transcode attempt started', [
                            'jobId' => $jobId->toString(),
                            'generation' => $generation,
                            'revision' => $active->runtime->desiredRevision,
                            'position' => $active->runtime->desired->position,
                            'sourceStart' => $startTime,
                            'claimToAdmissionMs' => $claimToAdmissionMs,
                            'probeMs' => $probeMs,
                            'subtitleResolutionMs' => self::elapsedMilliseconds($restartStartedAt, $subtitleResolvedAt),
                            'reapMs' => self::elapsedMilliseconds($subtitleResolvedAt, $reapedAt),
                            'prepareAndSpawnMs' => self::elapsedMilliseconds($reapedAt, $attemptStartedAt),
                        ]);
                        $firstPublicationMs = $firstCoverageMs = null;
                        $firstCoverageRevision = null;
                        $paused = $throttled = $ready = $finished = false;
                        $sealedSegments = null;
                        $seen = [];
                        $publication = null;
                        $nativeClockCaptured = false;
                    } else {
                        // Only after old-generation work has been retired may a new revision acknowledge effects.
                        $active = $latest;
                    }
                    $desiredPaused = $active->runtime->desired->status === 'paused';
                    $localPosition = $latest->runtime->desired->position - $startTime;
                    $remainingDuration = $duration - $startTime;
                    $cursorCovered = $publication?->covers($localPosition, $hasAudio, $remainingDuration) ?? false;
                    $mustPause = ($desiredPaused && $ready && $cursorCovered) || $throttled;
                    if ($mustPause !== $paused && !$finished) {
                        if ($mustPause) {
                            $this->streamManager->pauseStream($jobId);
                        } else {
                            $this->streamManager->resumeStream($jobId);
                        }
                        $paused = $mustPause;
                    }
                    if (!$finished) {
                        $finished = !$this->streamManager->pollOnce($jobId);
                    }
                    $this->assertCurrent($active, $local, $stopRequested);
                    if ($output === null) {
                        throw new RuntimeException('Generation output has not initialized.');
                    }
                    $publication = $this->streamManager->publication($jobId);
                    if ($admitted) {
                        $work = $this->streamManager->encoderWork($jobId);
                        $this->admission?->observe($jobId, $work);
                    }
                    if (
                        !$nativeClockCaptured && $publication !== null && !$publication->complete
                        && isset($publication->mpdAttributes['availabilityStartTime'])
                    ) {
                        $this->captureNativeClock($output, $publication->mpdAttributes['availabilityStartTime']);
                        $nativeClockCaptured = true;
                    }
                    $videoTrack = $publication?->track(MediaTrack::Video);
                    $cursorCovered = $publication?->covers($localPosition, $hasAudio, $remainingDuration) ?? false;
                    if (!$ready && $attemptStartedAt !== null) {
                        if ($firstCoverageRevision !== $active->runtime->desiredRevision) {
                            $firstCoverageMs = null;
                            $firstCoverageRevision = null;
                        }
                        if (($videoTrack->segments ?? []) !== [] && (!$hasAudio || ($publication->track(MediaTrack::Audio)->segments ?? []) !== [])) {
                            $firstPublicationMs ??= self::elapsedMilliseconds($attemptStartedAt, hrtime(true));
                        }
                        if ($cursorCovered) {
                            $firstCoverageMs ??= self::elapsedMilliseconds($attemptStartedAt, hrtime(true));
                            $firstCoverageRevision = $active->runtime->desiredRevision;
                        }
                    }
                    $new = [];
                    foreach ($videoTrack->segments ?? [] as $segment) {
                        if (!isset($seen[$segment->ordinal])) {
                            $path = $output . '/' . $segment->file;
                            $new[$segment->ordinal] = ['path' => $path, 'size' => (int) filesize($path),
                                'duration' => $segment->duration / $videoTrack->timescale];
                        }
                    }
                    if ($new !== [] && $videoTrack !== null) {
                        $init = $output . '/' . $videoTrack->initFile;
                        $this->persist($active, function (TranscodeJob $fresh) use ($new, $init): void {
                            $fresh->setInitSegmentPath($init);
                            foreach ($new as $index => $segment) {
                                $fresh->markSegmentCompleted(
                                    $index,
                                    $segment['path'],
                                    $segment['size'],
                                    $segment['duration'],
                                );
                            }
                        });
                        foreach ($new as $index => $segment) {
                            $seen[$index] = true;
                        }
                    }
                    if (
                        (!$ready || $appliedRevision !== $active->runtime->desiredRevision)
                        && $cursorCovered
                        && ($ready || $desiredPaused || self::coversRunway(
                            $publication,
                            $active->runtime->desired->position,
                            $localPosition,
                            $hasAudio,
                            $remainingDuration,
                        ))
                    ) {
                        if ($desiredPaused && !$paused && !$finished) {
                            $this->streamManager->pauseStream($jobId);
                            $paused = true;
                        }
                        // Readiness and control acknowledgement use this immutable execution fence.
                        if (!$this->ownership->observe($active, 'ready', $output)) {
                            continue;
                        }
                        if (!$ready && $attemptStartedAt !== null) {
                            $this->logger->debug('Video transcode attempt ready', [
                                'jobId' => $jobId->toString(),
                                'generation' => $generation,
                                'revision' => $active->runtime->desiredRevision,
                                'firstPublicationMs' => $firstPublicationMs,
                                'firstCoverageMs' => $firstCoverageMs,
                                'firstCoverageRevision' => $firstCoverageRevision,
                                'readyMs' => self::elapsedMilliseconds($attemptStartedAt, hrtime(true)),
                            ]);
                        }
                        $ready = true;
                        $this->persistSessionReady($active);
                        // Only now: without an answer to that, the next pass has to do it again.
                        $appliedRevision = $active->runtime->desiredRevision;
                    }
                    if ($finished) {
                        // A control revision, such as a playback progress report, can land while the
                        // completion persists; the retry then records the sealed generation again
                        // instead of judging a publication whose stream has already stopped.
                        if ($sealedSegments === null) {
                            if (
                                !$ready || $publication === null || !$publication->complete || $videoTrack === null
                                || ($hasAudio && $publication->track(MediaTrack::Audio) === null)
                            ) {
                                throw new RuntimeException('Encoder exited before publishing complete playable tracks.');
                            }
                            $this->assertCurrent($active, $local, $stopRequested);
                            $this->streamManager->stopStream($jobId);
                            if ($selection !== null) {
                                $outputProbeKey = $this->processPool->probePublishedPresentation(
                                    $job,
                                    $output . '/manifest.mpd',
                                    $active->runtime->generation,
                                );
                                $outputProbe = VideoProbeResult::fromProbeOutput(json_decode(
                                    $this->awaitHelper(
                                        $outputProbeKey,
                                        'The published presentation probe',
                                        $active,
                                        $local,
                                        $stopRequested,
                                    ),
                                    true,
                                    512,
                                    JSON_THROW_ON_ERROR,
                                ));
                                $this->publishOutputMetadata($output, $outputProbe);
                            }
                            $this->sealCompletedGeneration($output);
                            $sealedSegments = count($videoTrack->segments);
                        }
                        $this->persist($active, static function (TranscodeJob $fresh) use ($sealedSegments): void {
                            $fresh->setTotalSegments($sealedSegments);
                            if ($fresh->getStatus() === TranscodeStatus::InProgress) {
                                $fresh->markCompleted();
                            }
                        });
                        if ($this->ownership->observe($active, 'complete', $output)) {
                            return;
                        }
                        continue;
                    }
                    $ahead = ($videoTrack?->end() ?? 0.0) - $localPosition;
                    if ($ahead >= self::PAUSE_LEAD_SECONDS) {
                        $throttled = true;
                    } elseif ($ahead <= self::RESUME_LEAD_SECONDS) {
                        $throttled = false;
                    }
                    Async::sleep(0.1);
                } catch (TranscodeStreamReplaced) {
                    continue;
                } catch (DriverException $error) {
                    if (!$local->isActive() || !UnansweredQuery::caused($error)) {
                        throw $error;
                    }
                    // Each pass starts from the refreshed claim, so what this one did not record is done again.
                    Async::sleep(0.25);
                }
            }
        } catch (TranscodeLoopOwnershipLost) {
            $this->logger->info('Video execution stopped after authority changed', ['jobId' => $jobId->toString()]);
        } catch (Throwable $error) {
            if ($error instanceof NativeExecutionException) {
                $nativeFailure = $error;
            }
            $this->streamManager->stopStream($jobId);
            if ($local->isActive() && !$stopRequested()) {
                try {
                    $this->recordFailure($active, $local, $stopRequested, self::failureReason($error));
                } catch (TranscodeLoopOwnershipLost|TranscodeStreamReplaced) {
                }
            }
            $this->logger->error('Video execution failed', ['jobId' => $jobId->toString(), 'exception' => $error]);
        } finally {
            $local->close();
            $cleanup = [];
            if ($timer !== null) {
                $cleanup[] = fn() => $this->renewalTimer->clear($timer);
            }
            $cleanup[] = fn() => $this->streamManager->stopStream($jobId);
            $cleanup[] = fn() => $this->processPool->shutdown();
            $cleanup[] = fn() => $this->ownership->release($active);
            if ($admitted && $tier instanceof QualityTier) {
                $sourceHeight = $probe === null ? 1080 : $probe->height;
                $sourceCodec = $probe === null ? '' : $probe->videoCodec;
                $cleanup[] = function () use ($jobId, $tier, $targetBitrate, $sourceHeight, $sourceCodec, $hardware): void {
                    $work = $this->streamManager->takeEncoderWork($jobId);
                    $this->admission?->complete(
                        $jobId,
                        $tier->name,
                        $targetBitrate,
                        $sourceHeight,
                        $sourceCodec,
                        $hardware,
                        $work,
                    );
                };
            }
            foreach ($cleanup as $operation) {
                try {
                    $operation();
                } catch (Throwable $error) {
                    if ($error instanceof NativeExecutionException) {
                        $nativeFailure ??= $error;
                    }
                    $this->logger->error(
                        'Video execution cleanup failed',
                        [
                            'jobId' => $jobId->toString(),
                            'exception' => $error,
                        ],
                    );
                }
            }
            if ($nativeFailure !== null) {
                throw $nativeFailure;
            }
        }
    }

    private static function elapsedMilliseconds(int $start, int $end): float
    {
        return ($end - $start) / 1_000_000;
    }

    /** A disc demuxer estimates a title's length from its streams, while the disc's navigation tables state it. */
    private static function sourceDuration(VideoSourceMetadata $video, VideoProbeResult $probe): float
    {
        return self::statedDuration($video) ?? $probe->duration;
    }

    private static function statedDuration(VideoSourceMetadata $video): ?float
    {
        $stated = $video->discTitle === null ? null : $video->duration;

        return $stated !== null && is_finite($stated) && $stated > 0.0 ? $stated : null;
    }

    /** @param callable(): bool $stopRequested */
    private function hasLocalVideoCoverage(
        TranscodeJob $job,
        VideoSourceInput $source,
        VideoProbeResult $probe,
        float $start,
        TranscodeExecutionClaim $claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
    ): bool {
        $origin = $probe->sourceTimestampOrigin ?? $probe->containerStartTime;
        if ($origin === null || !is_finite($origin) || $origin < 0.0 || $probe->videoStreamIndex === null) {
            return false;
        }
        $start += $origin;
        $target = $claim->runtime->desired->position + $origin;
        $this->assertCurrent($claim, $local, $stopRequested);
        $key = $this->processPool->probeVideoPackets(
            $job, $source, $probe->videoStreamIndex, $claim->runtime->generation, $start, $target + 1.0,
        );
        $deadline = hrtime(true) + 3_000_000_000;
        do {
            $this->assertCurrent($claim, $local, $stopRequested);
            $result = $this->processPool->readResult($key);
            if ($result !== null) {
                if ($result['status'] !== 'ok') {
                    return false;
                }
                try {
                    $packets = json_decode($result['data'], true, 512, JSON_THROW_ON_ERROR)['packets'] ?? null;
                } catch (\JsonException) {
                    return false;
                }
                return self::packetsCoverInterval($packets, $start, $target);
            }
            if (hrtime(true) >= $deadline) {
                // The pool shut down when this generation began, so the packet probe is its only helper.
                $this->processPool->shutdown();
                return false;
            }
            Async::sleep(0.1);
        } while (true);
    }

    /**
     * Whether the publication holds the runway after a cursor, or the rest of a source that ends
     * sooner. A cursor at zero needs none: the player plays from the first segment.
     */
    private static function coversRunway(
        ?PublishedPresentation $publication,
        float $position,
        float $localPosition,
        bool $hasAudio,
        float $remainingDuration,
    ): bool {
        if ($publication === null) {
            return false;
        }
        if ($position <= 0.0 || $publication->complete) {
            return true;
        }
        $runway = min(self::READY_RUNWAY_SECONDS, $remainingDuration - $localPosition) - self::READY_RUNWAY_TOLERANCE_SECONDS;

        return $runway <= 0.0 || $publication->covers($localPosition + $runway, $hasAudio, $remainingDuration);
    }

    private static function packetsCoverInterval(mixed $packets, float $start, float $target): bool
    {
        if (!is_array($packets) || !array_is_list($packets) || count($packets) > 2048) {
            return false;
        }
        $timestamps = [];
        foreach ($packets as $packet) {
            $timestamp = is_array($packet) ? ($packet['pts_time'] ?? null) : null;
            if (!is_numeric($timestamp) || !is_finite((float) $timestamp)) {
                return false;
            }
            $timestamps[] = (float) $timestamp;
        }
        sort($timestamps, SORT_NUMERIC);
        $covered = $start;
        foreach ($timestamps as $timestamp) {
            if ($timestamp < $start) {
                continue;
            }
            if ($timestamp - $covered > self::LOCAL_FRAME_GAP_SECONDS) {
                return false;
            }
            $covered = $timestamp;
            if ($covered >= $target) {
                return true;
            }
        }
        return false;
    }

    /**
     * The video's file as it resolves inside one of the libraries that hold the video. The
     * session was authorized when it was created, so the scope is unrestricted: the worker
     * needs containment, not a second access check. A stored path that now leaves its library,
     * such as a link retargeted after import, resolves to nothing.
     */
    private function source(Uuid $videoId): VideoSourceMetadata
    {
        $video = $this->videos->findByUuid($videoId);
        $source = $video === null ? null : $this->videos->getSourceMetadata($video->getPublicId(), LibraryReadScope::unrestricted());

        return $source ?? throw new RuntimeException('The source video is not available inside its library.');
    }

    /**
     * A control revision, such as a playback report, refuses a write fenced on the claim it
     * moved past. The failure is then recorded again under the refreshed claim, so it is
     * neither lost nor decided again; markFailed() leaves a failed job as it is. The caller's
     * claim follows each refresh, also when recording ends in an exception: the release is
     * fenced on the revision, so a release under the claim the run failed with would leave the
     * claim in place until its lease expires.
     *
     * @param callable(): bool $stopRequested
     */
    private function recordFailure(
        TranscodeExecutionClaim &$claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
        string $reason,
    ): void {
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->persist($claim, static fn(TranscodeJob $fresh) => $fresh->markFailed($reason));
                if ($this->ownership->observe($claim, 'failed', error: $reason) || $attempt >= self::FAILURE_RECORD_ATTEMPTS) {
                    return;
                }
            } catch (TranscodeStreamReplaced $replaced) {
                if ($attempt >= self::FAILURE_RECORD_ATTEMPTS) {
                    throw $replaced;
                }
            }
            $claim = $this->refresh($claim, $local, $stopRequested);
        }
    }

    /**
     * The reason a failed job and its execution record: the exception's message, or, for an
     * exception without one, its class and where it was thrown, the fields the media child's
     * failure diagnostic names. Job listings show the reason, so it carries no directory. What a
     * database driver says of its connection tells a member nothing.
     */
    private static function failureReason(Throwable $error): string
    {
        if (UnansweredQuery::caused($error)) {
            return 'The database did not answer.';
        }
        if (trim($error->getMessage()) !== '') {
            return $error->getMessage();
        }
        // An anonymous class's name carries its file's path after a NUL byte.
        $class = strstr($error::class, "\0", true) ?: $error::class;

        return sprintf('%s at %s:%d', basename(strtr($class, '\\', '/')), basename($error->getFile()), $error->getLine());
    }

    /**
     * The source's digest must still be the one admitted. The digest reads the whole file; its check
     * stops it within one check interval and one read of a stop or a lost lease, and within a second
     * and one read of a cancellation, which only the claim's record shows. A seek, pause or resume
     * leaves the admitted source as it was, so the digest reads on through the revision; the first
     * generation then starts from the claim's latest record.
     *
     * @param callable(): bool $stopRequested
     * @return TranscodeExecutionClaim the claim's latest record, which names the cancellation that ended the digest
     */
    private function verifySource(
        string $path,
        string $expected,
        TranscodeExecutionClaim $claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
    ): TranscodeExecutionClaim {
        $recordReadAt = 0;
        try {
            $digest = $this->sourceDigest->digest($path, function () use (&$claim, $local, $stopRequested, &$recordReadAt): void {
                if (hrtime(true) >= $recordReadAt) {
                    $claim = $this->refresh($claim, $local, $stopRequested);
                    if ($claim->runtime->desired->status === 'cancelled') {
                        throw new TranscodeStreamReplaced();
                    }
                    $recordReadAt = hrtime(true) + 1_000_000_000;
                    return;
                }
                $local->assertOwned();
                if ($stopRequested()) {
                    throw new TranscodeLoopOwnershipLost();
                }
            });
        } catch (TranscodeStreamReplaced) {
            return $claim;
        }
        if (!hash_equals($expected, $digest)) {
            throw new RuntimeException('The admitted source changed before copy execution.');
        }

        return $claim;
    }

    private function encoder(): SegmentEncoder
    {
        return ($this->segmentEncoder)();
    }

    /**
     * A copy converts the AAC it would otherwise pass through when that audio starts after the copy's
     * boundary, so the conversion's silence fills the gap; see CopySourceTiming::audioStartsAfter().
     * Where audio cannot be encoded the copy keeps the audio and logs the delay, which Chromium will not apply.
     */
    private function convertsLateAudio(?CopySourceTiming $timing, bool $hasAudio, float $boundary, TranscodeJob $job): bool
    {
        if ($timing === null || !$hasAudio || !$timing->audioStartsAfter($boundary)) {
            return false;
        }
        if ($this->executionPolicy->permits(MediaOperation::VideoEncode)) {
            return true;
        }
        $this->logger->warning('A copied audio track starts after its video, and this deployment cannot pad it', [
            'jobId' => $job->getId()->toString(),
            'audioDelayMs' => (int) round($timing->audioDelay($boundary) * 1000),
        ]);
        return false;
    }

    /**
     * An encode, or a copy that converts its audio, that would use the session's AAC implementation
     * fails before the spawn when the binary lacks it.
     */
    private function assertAacImplementationAvailable(
        DesiredTranscodeState $desired,
        bool $audioCopied,
        bool $hasAudio,
        ?string $sourceAudioCodec,
    ): void {
        $implementation = $desired->aacImplementation;
        if ($audioCopied || !$hasAudio || $implementation === null) {
            return;
        }
        if ($desired->audioProfile->codec === 'aac' || $sourceAudioCodec === 'aac') {
            $this->aacProbe->assertAvailable($implementation);
        }
    }

    /**
     * @param string $helper what the helper does, named in its failure
     * @param callable(): bool $stopRequested
     */
    private function awaitHelper(
        string $key,
        string $helper,
        TranscodeExecutionClaim $claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
    ): string {
        do {
            $this->refresh($claim, $local, $stopRequested);
            $result = $this->processPool->readResult($key);
            if ($result !== null) {
                if ($result['status'] !== 'ok') {
                    throw new RuntimeException(sprintf('%s failed: %s', $helper, $result['data']));
                }
                return $result['data'];
            }
            Async::sleep(0.1);
        } while (true);
    }

    /**
     * @param callable(): bool $stopRequested
     *
     * @return list<array{key_frame: int, best_effort_timestamp_time: float}>
     */
    private function awaitKeyframes(
        string $key,
        TranscodeExecutionClaim $claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
    ): array {
        return CopySourceTiming::keyframes($this->awaitHelper($key, 'The source keyframe listing', $claim, $local, $stopRequested));
    }

    /**
     * The keyframe a Blu-ray title starts on when it is read from an entry point's offset, on the title's
     * clock. The EP map gives its time only to 5.7 ms, while the copy's timeline is cut at it exactly.
     *
     * @param callable(): bool $stopRequested
     */
    private function entryKeyframe(
        TranscodeJob $job,
        VideoSourceInput $source,
        int $streamIndex,
        int $offset,
        CopySourceTiming $timing,
        float $position,
        TranscodeExecutionClaim $claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
    ): float {
        $key = $this->processPool->probeCopyEntryKeyframe($job, $source, $streamIndex, $claim->runtime->generation, $offset);
        $keyframe = CopySourceTiming::keyframes($this->awaitHelper($key, 'The entry point keyframe probe', $claim, $local, $stopRequested))[0] ?? null;
        $time = $keyframe['best_effort_timestamp_time'] ?? null;
        if ($time === null || $time < $timing->origin || $time > $timing->origin + $position) {
            throw new RuntimeException('The Blu-ray entry point does not start on a keyframe before the position.');
        }

        return $time;
    }

    private function startRenewal(
        TranscodeLoopOwnership $local,
        TranscodeExecutionClaim $claim,
        callable $stopRequested,
    ): int {
        $jobId = $claim->runtime->jobId;
        $nextRenewal = hrtime(true) + 3_000_000_000;
        return $this->renewalTimer->tick(250, function () use ($local, $jobId, $stopRequested, &$nextRenewal): void {
            if ($stopRequested() || !$local->isActive()) {
                $local->markLost();
                $this->streamManager->stopStream($jobId);
                return;
            }
            if (hrtime(true) >= $nextRenewal) {
                $nextRenewal = hrtime(true) + 3_000_000_000;
                if (!$local->renew(self::LEASE_SECONDS)) {
                    $this->streamManager->stopStream($jobId);
                }
            }
        });
    }

    /**
     * Repeats a step that got no answer from the database, for as long as the local lease lasts. The
     * step must be one that can be done twice. An encoder that runs goes on meanwhile.
     *
     * @template T
     * @param Closure(): T $step
     * @return T
     */
    private function answered(Closure $step, TranscodeLoopOwnership $local, callable $stopRequested): mixed
    {
        while (true) {
            $local->assertOwned();
            if ($stopRequested()) {
                throw new TranscodeLoopOwnershipLost();
            }
            try {
                return $step();
            } catch (Throwable $error) {
                if (!UnansweredQuery::caused($error)) {
                    throw $error;
                }
                Async::sleep(0.25);
            }
        }
    }

    private function refresh(TranscodeExecutionClaim $claim, TranscodeLoopOwnership $local, callable $stopRequested): TranscodeExecutionClaim
    {
        $fresh = $this->answered(fn(): ?TranscodeExecutionClaim => $this->ownership->refresh($claim), $local, $stopRequested);
        $local->assertOwned();
        if ($fresh === null) {
            throw new TranscodeLoopOwnershipLost();
        }
        return $fresh;
    }

    private function assertCurrent(
        TranscodeExecutionClaim $claim,
        TranscodeLoopOwnership $local,
        callable $stopRequested,
    ): void {
        $fresh = $this->refresh($claim, $local, $stopRequested);
        if (
            $fresh->runtime->generation !== $claim->runtime->generation
            || $fresh->runtime->desiredRevision !== $claim->runtime->desiredRevision
        ) {
            throw new TranscodeStreamReplaced();
        }
    }

    /** @param callable(TranscodeJob): void $operation */
    private function persist(TranscodeExecutionClaim $claim, callable $operation): void
    {
        if (
            !$this->ownership->withOwnership($claim, function () use ($claim, $operation): void {
                $fresh = $this->jobPort->findByUuid($claim->runtime->jobId);
                if ($fresh === null) {
                    throw new RuntimeException('Transcode job disappeared.');
                }
                $operation($fresh);
                $this->jobPort->save($fresh);
            })
        ) {
            throw new TranscodeStreamReplaced();
        }
    }

    private function persistSessionReady(TranscodeExecutionClaim $claim): void
    {
        if (
            !$this->ownership->withOwnership($claim, function () use ($claim): void {
                $session = $this->sessionPort->findByUuid($claim->runtime->sessionId);
                if ($session === null) {
                    return;
                }
                if ($session->getSessionState() === SessionState::Pending) {
                    $session->markPreparing();
                }
                if ($session->getSessionState() === SessionState::Preparing) {
                    $session->markActive();
                    if ($claim->runtime->desired->status === 'paused') {
                        $session->markPaused();
                    }
                    $this->sessionPort->save($session);
                }
            })
        ) {
            throw new TranscodeStreamReplaced();
        }
    }

    private function sourceEncoder(TranscodeExecutionClaim $claim, VideoProbeResult $probe): SegmentEncoder
    {
        $burnsIn = $claim->runtime->desired->presentationSelection?->selectedSubtitleKey !== null;

        return $this->encoder()->forSource($burnsIn, $probe->isTurned());
    }

    private function jobOutput(
        TranscodeExecutionClaim $claim,
        VideoProbeResult $probe,
        QualityTier|string $tier,
        bool $convertsAudio,
    ): JobOutput {
        $audioProfile = $claim->runtime->desired->audioProfile;
        if ($tier instanceof QualityTier) {
            $encoder = $this->sourceEncoder($claim, $probe);

            return new JobOutput(
                videoCodec: self::encodedCodec($encoder->getEncoderProfile()->encoder),
                videoBitrate: $encoder->encodedTier($tier)->videoBitrate,
                framerate: $probe->framerate > 0.0 ? SegmentEncoder::encodedFrameRate($probe->framerate) : 0.0,
                audioCodec: $probe->hasAudio() ? $audioProfile->codec : null,
                audioBitrate: $probe->hasAudio() ? $audioProfile->bitrate : 0,
            );
        }
        $audio = $probe->selectedAudioStream();
        [$audioCodec, $audioBitrate] = match (true) {
            $claim->runtime->desired->presentationSelection?->audioStreamIndex === null => [null, 0],
            $convertsAudio => ['aac', $audioProfile->bitrate],
            default => [$audio->codec ?? 'aac', $audio->bitrate ?? 0],
        };

        return new JobOutput($probe->videoCodec, $probe->videoBitrate, $probe->framerate, $audioCodec, $audioBitrate);
    }

    private static function encodedCodec(string $encoder): string
    {
        return match (true) {
            str_contains($encoder, '264') => 'h264',
            str_contains($encoder, '265'), str_contains($encoder, 'hevc') => 'hevc',
            str_contains($encoder, 'vvc'), str_contains($encoder, 'vvenc') => 'vvc',
            str_contains($encoder, 'av1') => 'av1',
            default => throw new RuntimeException('Unknown output video codec.'),
        };
    }

    private function writeMetadata(
        string $output,
        TranscodeExecutionClaim $claim,
        VideoProbeResult $probe,
        JobOutput $jobOutput,
        float $startTime,
        float $duration,
        float $targetDuration,
        ?PresentationSelection $actualSelection,
        string $source,
        bool $convertsAudio,
    ): void {
        $selection = $claim->runtime->desired->presentationSelection;
        $copy = $selection?->mode === 'copy';
        $metadata = json_encode([
            'schemaVersion' => 2, 'generation' => $claim->runtime->generation,
            'videoCodec' => $jobOutput->videoCodec,
            'videoEncoder' => $copy ? 'copy' : $this->sourceEncoder($claim, $probe)->getEncoderProfile()->encoder,
            'audioCodec' => $jobOutput->audioCodec,
            'audioProfile' => $claim->runtime->desired->audioProfile->jsonSerialize(),
            'startTime' => $startTime,
            'presentationSelection' => $actualSelection?->jsonSerialize(),
            'hlsTargetDuration' => $targetDuration,
            'sourceSize' => filesize($source), 'sourceModified' => filemtime($source),
            'audioChannels' => $copy && !$convertsAudio
                ? $this->copyAudioChannels($probe, $selection->audioStreamIndex)
                : $claim->runtime->desired->audioProfile->channelCount,
            'duration' => $duration, 'nativeAvailabilityStartTime' => null,
        ], JSON_THROW_ON_ERROR);
        $this->publishMetadata($output . '/generation.json', $metadata, 'Unable to publish generation metadata.');
    }

    private function sealCompletedGeneration(string $output): void
    {
        $path = $output . '/generation.json';
        $metadata = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $metadata['complete'] = true;
        $this->publishMetadata(
            $path,
            json_encode($metadata, JSON_THROW_ON_ERROR),
            'Unable to seal the completed presentation.',
        );
    }

    private function publishOutputMetadata(string $output, VideoProbeResult $probe): void
    {
        $path = $output . '/generation.json';
        $metadata = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $metadata['pixelFormat'] = $probe->pixFmt;
        $metadata['bitDepth'] = $probe->pixFmt === null ? null : (preg_match(
            '/(?:p|gray|gbrp)(9|10|12|14|16)(?:le|be)?$/D',
            $probe->pixFmt,
            $match,
        ) === 1 ? (int) $match[1] : 8);
        $metadata['hdr'] = $probe->colorSpace === null ? null : $probe->isHdr();
        $metadata['audioChannels'] = $probe->hasAudio() ? $probe->audioChannels : null;
        $metadata['videoCodec'] = $probe->videoCodec;
        $metadata['audioCodec'] = $probe->hasAudio() ? $probe->audioCodec : null;
        $this->publishMetadata(
            $path,
            json_encode($metadata, JSON_THROW_ON_ERROR),
            'Unable to publish verified output metadata.',
        );
    }

    private function copyAudioChannels(VideoProbeResult $probe, ?int $index): ?int
    {
        return array_find($probe->audioStreams, static fn(AudioStreamInfo $stream): bool => $stream->streamIndex === $index)?->channels;
    }

    private function captureNativeClock(string $output, string $availabilityStartTime): void
    {
        $path = $output . '/generation.json';
        $metadata = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $metadata['nativeAvailabilityStartTime'] = $availabilityStartTime;
        $this->publishMetadata(
            $path,
            json_encode($metadata, JSON_THROW_ON_ERROR),
            'Unable to publish the native presentation clock.',
        );
    }

    private function publishMetadata(string $path, string $contents, string $error): void
    {
        $temporary = $path . '.part';
        if (file_put_contents($temporary, $contents) === false || !rename($temporary, $path)) {
            throw new RuntimeException($error);
        }
    }
}
