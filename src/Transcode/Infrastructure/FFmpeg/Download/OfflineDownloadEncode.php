<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\DownloadAudio;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\OfflineEstimate;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\OfflineFileMetadata;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\LocalProcessTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use Exception;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A download's encode in its media child: the source checked against its pin, the audio tracks once
 * each, the video chunk by chunk, then the join. Every command asks the monitor whether to go on,
 * and a stopped encode keeps the closed chunks and audio tracks in the work directory, so the next
 * run resumes from them; a chunk closed under another encoder's parameters is encoded again.
 *
 * A quality-level download encodes every chunk at its level's constant-quality value. The bitrate
 * and size modes run the budget loop, which sets each chunk's rate from the bytes the closed chunks
 * and the other tracks took; a size-mode file over its target encodes its last chunk again. The
 * file carries the selected audio tracks and text subtitles, the source's chapters, and the title's
 * tags and cover. The source is checked against its pin again before the join, so that no file mixes
 * two versions of it.
 *
 * A quality-level estimate checks the source the same way and measures sample encodes with the
 * download's encoder and settings; the audio's bytes are predicted from its rates.
 */
final readonly class OfflineDownloadEncode
{
    private const int COMMAND_TIMEOUT_SECONDS = 4 * 3600;
    private const int PROBE_TIMEOUT_SECONDS = 120;

    private const int AAC_FRAME_SAMPLES = 1024;

    /** What FFmpeg, PHP and ffprobe report when a write finds the disk or the quota full. */
    private const string DISK_FULL = '/No space left on device|out of free disk space|Disk quota exceeded/';

    public function __construct(
        private VideoPortInterface $videos,
        private SystemSettingsPortInterface $settings,
        private AacImplementationProbe $aacProbe,
        private ChunkPlanner $planner,
        private DownloadCommandBuilder $commands,
        private OfflineMuxer $muxer,
        private HdrSideDataProbe $sideData,
        private SampleEncoder $samples,
        private DownloadSubtitles $subtitles,
        private CopiedAudioRate $audioRate,
        private string $ffprobePath = '/usr/bin/ffprobe',
    ) {
    }

    /**
     * @return ?int the file's bytes, or null when the monitor stopped the encode
     *
     * @throws OfflineEncodeFailedException
     */
    public function encode(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor, ?QualifiedDownloadEncoders $qualified): ?int
    {
        return self::guarded($monitor, fn (): ?int => $this->encodeFile($request, $monitor, $qualified));
    }

    /**
     * @return ?OfflineEstimate null when the monitor stopped the estimate
     *
     * @throws OfflineEncodeFailedException
     */
    public function estimate(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor, ?QualifiedDownloadEncoders $qualified): ?OfflineEstimate
    {
        return self::guarded($monitor, fn (): ?OfflineEstimate => $this->measure($request, $monitor, $qualified));
    }

    /**
     * Runs an encode or an estimate so that every failure in it leaves as the download's own: the media
     * child serves other work after this one. Only a command the native daemon may still be running
     * is passed on, because the worker has to contain it.
     *
     * @template T
     * @param callable(): T $work
     * @return T|null null when the monitor stopped the work, whose commands then fail
     *
     * @throws OfflineEncodeFailedException
     */
    private static function guarded(OfflineEncodeMonitorInterface $monitor, callable $work): mixed
    {
        try {
            return $work();
        } catch (OfflineEncodeFailedException $failure) {
            throw $failure;
        } catch (Exception $failure) {
            if ($failure instanceof NativeExecutionException && $failure->uncertain) {
                throw $failure;
            }

            return $monitor->proceed() ? throw self::failure($failure) : null;
        }
    }

    private function encodeFile(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor, ?QualifiedDownloadEncoders $qualified): ?int
    {
        $video = $this->prepare($request, $request->rateMode, $monitor, $qualified);
        if ($video === null) {
            return null;
        }
        $manifest = ChunkManifest::load($request->workDirectory) ?? $this->plan($video, $request->workDirectory, $monitor);
        $video = $manifest->plan->constantRate ? $video : $video->withVariableRate();
        $duration = $manifest->plan->duration();
        $publicId = PublicId::fromString($this->source($request)->publicId);
        $subtitles = $this->subtitles->extract($request, $video, $publicId, $manifest->plan->start(), $duration, $monitor->proceed(...));
        $video = $video->withBurnIn($subtitles->burnIn);
        $tracks = $this->audio($request, $video, $manifest, $duration, $monitor);
        if ($tracks === null) {
            return null;
        }
        $parts = new DownloadFileParts($tracks, $subtitles->tracks, self::tags($request->metadata), self::cover($request));
        $control = $this->rateControl($request, $video, $manifest, $parts, $monitor);
        $video = $control === null ? $video : $video->withPeakBitrate($control->peakBitrate());
        $hash = $this->commands->parameterHash($video);
        $quality = $control === null ? self::qualityRate($video, $request->rateValue) : null;
        self::reportVideo($manifest, $hash, $monitor);
        foreach ($manifest->remaining($hash) as $chunk) {
            $rate = $quality ?? $control->chunkRate($chunk, $manifest->remaining($hash), $manifest->closedBytes($hash));
            if (!$this->chunk($video, $manifest, $hash, $chunk, $rate, false, $request->threads, $monitor)) {
                return null;
            }
            self::reportVideo($manifest, $hash, $monitor);
        }

        return $this->join($video, $manifest, $hash, $parts, $control, $request, $monitor);
    }

    private static function reportVideo(ChunkManifest $manifest, string $hash, OfflineEncodeMonitorInterface $monitor): void
    {
        $closed = $manifest->plan->frames() - array_sum(array_column($manifest->remaining($hash), 'frames'));
        $monitor->progress(OfflineEncodeStage::Video, intdiv(100 * $closed, $manifest->plan->frames()));
    }

    private function measure(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor, ?QualifiedDownloadEncoders $qualified): ?OfflineEstimate
    {
        $video = $this->prepare($request, DownloadRateMode::Quality, $monitor, $qualified);
        if ($video === null) {
            return null;
        }
        $rate = self::qualityRate($video, $request->level);
        $measured = $this->samples->measure($video, $request->sourceHash, $rate, $request->model, $request->workDirectory, $monitor, $request->threads, $qualified?->libplaceboDevice());
        if ($measured === null) {
            return null;
        }
        $audio = $this->audioEstimate($request, $video, $measured->seconds, $monitor);

        return new OfflineEstimate(
            $measured->videoBytes + array_sum(array_column($audio, 'bytes')) + DownloadRateControl::indexBytes($measured->frames, $audio),
            $measured->samples,
            $request->model,
            round($measured->meanScore(), 2),
            round($measured->lowScore(), 2),
            VmafScorer::basis($video),
        );
    }

    /**
     * An encoder that makes downloads of the codec at the bit depth in the rate mode, fed by the
     * libplacebo device when one filters the picture: the pinned one when it still qualifies,
     * otherwise the first the media worker prefers.
     */
    public static function chooseEncoder(?QualifiedDownloadEncoders $qualified, string $codec, int $bitDepth, DownloadRateMode $mode, ?string $pinned = null, ?LibplaceboDevice $device = null): ?DownloadEncoder
    {
        $candidates = $qualified?->covering($codec, $bitDepth, $mode, $device) ?? [];

        return array_find($candidates, static fn (DownloadEncoder $encoder): bool => $encoder->encoder === $pinned) ?? $candidates[0] ?? null;
    }

    /**
     * The encoder and the libplacebo device of a download. A Dolby Vision profile 5 picture takes
     * the worker's libplacebo device, and on lavapipe only up to its frame; an HDR picture
     * tone-mapped to SDR takes a measured GPU that feeds a qualified encoder, and the software tone
     * map otherwise.
     *
     * @return array{DownloadEncoder, ?LibplaceboDevice}
     *
     * @throws OfflineEncodeFailedException as encoder_unavailable when no device or encoder makes the download
     */
    public static function encoderAndDevice(
        ?QualifiedDownloadEncoders $qualified,
        string $codec,
        int $bitDepth,
        DownloadRateMode $mode,
        ?string $pinned,
        SourcePicture $picture,
        VideoProbeResult $probe,
        bool $keepHdr,
        ?QualityTier $tier,
    ): array {
        $device = $qualified?->libplaceboDevice();
        $unavailable = static fn (string $detail): OfflineEncodeFailedException => new OfflineEncodeFailedException(OfflineEncodeError::EncoderUnavailable, $detail);
        if ($picture->profile5()) {
            if ($device === null) {
                throw $unavailable('No Vulkan device on the media worker reshapes a Dolby Vision profile 5 picture.');
            }
            if (!$device->convertsFrame(...DownloadVideo::frameOf($probe, $picture, $tier))) {
                throw $unavailable(sprintf('%s reshapes a Dolby Vision profile 5 picture only up to %dx%d.', $device->name, ...LibplaceboDevice::LAVAPIPE_FRAME));
            }
            $encoder = self::chooseEncoder($qualified, $codec, $bitDepth, $mode, $pinned, $device);
        } else {
            $toneMapped = !$keepHdr && $probe->isHdr() && $device?->gpu() === true;
            $encoder = $toneMapped ? self::chooseEncoder($qualified, $codec, $bitDepth, $mode, $pinned, $device) : null;
            if ($encoder === null) {
                $device = null;
                $encoder = self::chooseEncoder($qualified, $codec, $bitDepth, $mode, $pinned);
            }
        }

        return [
            $encoder ?? throw $unavailable(sprintf('No qualified encoder makes %d-bit %s in the %s mode%s.', $bitDepth, $codec, $mode->value, $device === null ? '' : ' from libplacebo on ' . $device->name)),
            $device,
        ];
    }

    /**
     * The source checked against its pin and probed, the encoder chosen and named to the monitor,
     * and the work directory made.
     *
     * @return ?DownloadVideo null when the monitor stopped the encode
     */
    private function prepare(OfflineEncodeRequest|OfflineEstimateRequest $request, DownloadRateMode $mode, OfflineEncodeMonitorInterface $monitor, ?QualifiedDownloadEncoders $qualified): ?DownloadVideo
    {
        $input = VideoSourceInput::of($this->source($request));
        $probe = $this->probe($input, $monitor);
        if ($probe === null) {
            return null;
        }
        $picture = $this->sideData->probe($input);
        $tier = $request->resolution === QualityTier::SOURCE ? null : QualityTier::fromString($request->resolution);
        $bitDepth = DownloadEncoder::outputBitDepth($request->videoCodec, $request->keepHdr ? 10 : 8);
        [$encoder, $device] = self::encoderAndDevice($qualified, $request->videoCodec, $bitDepth, $mode, $request->pinnedEncoder, $picture, $probe, $request->keepHdr, $tier);
        $monitor->encoderChosen($encoder->encoder, $qualified->ffmpegBuild ?? '');
        if (!$monitor->proceed()) {
            return null;
        }
        new Filesystem()->mkdir($request->workDirectory, 0750);

        return new DownloadVideo($input, $probe, $picture, $encoder, $bitDepth, $request->keepHdr, $tier, sourceStartTime: $probe->containerStartTime, libplacebo: $device);
    }

    /**
     * The source as the catalog resolves it inside its library, checked against the download's pin: a
     * file whose size or modification time moved changed, as did a source the catalog hashes anew.
     */
    private function source(OfflineEncodeRequest|OfflineEstimateRequest $request): VideoSourceMetadata
    {
        $video = $this->videos->findByUuid($request->videoId);
        $source = $video === null ? null : $this->videos->getSourceMetadata($video->getPublicId(), LibraryReadScope::unrestricted());
        if ($source === null) {
            throw new OfflineEncodeFailedException(OfflineEncodeError::SourceUnavailable, 'The source video is not available inside its library.');
        }
        clearstatcache(true, $source->filePath);
        $file = $source->discTitle === null ? [@filesize($source->filePath), @filemtime($source->filePath)] : null;
        $changed = $source->hash !== $request->sourceHash
            || ($file !== null && $file !== [$request->sourceSize, $request->sourceModifiedAt]);

        return $changed
            ? throw new OfflineEncodeFailedException(OfflineEncodeError::SourceChanged, 'The source is no longer the file the download was created from.')
            : $source;
    }

    private function probe(VideoSourceInput $input, OfflineEncodeMonitorInterface $monitor): ?VideoProbeResult
    {
        $command = DiscInputConfinement::command(FFprobeArguments::video($input, $this->ffprobePath), $input);
        $result = ProcessExecutor::exec($command, self::PROBE_TIMEOUT_SECONDS, $monitor->proceed(...));
        if ($result['code'] !== 0) {
            return $monitor->proceed() ? throw self::commandFailed('The source could not be probed', $result['error']) : null;
        }
        try {
            $raw = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('ffprobe wrote an unreadable probe of the source.', previous: $error);
        }

        return VideoProbeResult::fromProbeOutput(is_array($raw) ? $raw : []);
    }

    private function plan(DownloadVideo $video, string $workDirectory, OfflineEncodeMonitorInterface $monitor): ChunkManifest
    {
        $plan = $this->planner->plan($video->source, $video->probe->sourceTimestampOrigin, $workDirectory, $monitor->proceed(...), $video->probe->framerate);
        $video->assertReadWhole($plan->duration());

        return ChunkManifest::create($workDirectory, $plan);
    }

    /**
     * The title's tags by the names the muxer writes.
     *
     * @return array<string, string>
     */
    private static function tags(OfflineFileMetadata $metadata): array
    {
        [$season, $episode] = [$metadata->seasonNumber, $metadata->episodeNumber];

        return array_filter([
            'title' => (string) $metadata->title,
            'date' => (string) $metadata->date,
            'show' => (string) $metadata->show,
            'season_number' => (string) $season,
            'episode_sort' => (string) $episode,
            'episode_id' => $season === null || $episode === null ? '' : sprintf('S%02dE%02d', $season, $episode),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * A copy of the poster in the work directory, which the join reads alone, named for the format it
     * holds: the muxer takes the picture's codec from its extension. A poster that is missing or in no
     * format MP4 takes leaves the file without a cover.
     */
    private static function cover(OfflineEncodeRequest $request): ?string
    {
        $poster = (string) $request->metadata->cover;
        $image = is_file($poster) ? @getimagesize($poster) : false;
        $extension = match ($image['mime'] ?? '') {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };
        $contents = $extension === null ? false : @file_get_contents($poster);
        if ($contents === false) {
            return null;
        }
        $cover = sprintf('%s/cover.%s', $request->workDirectory, $extension);
        new Filesystem()->dumpFile($cover, $contents);

        return $cover;
    }

    /**
     * Encodes each selected audio track the work directory does not hold yet. A track is written
     * under a temporary name and renamed when its command succeeded, so a stopped track starts again.
     *
     * @return ?list<MuxTrack> null when the monitor stopped the encode
     */
    private function audio(OfflineEncodeRequest $request, DownloadVideo $video, ChunkManifest $manifest, float $duration, OfflineEncodeMonitorInterface $monitor): ?array
    {
        $command = new DownloadAudioCommand(aacImplementation: $this->aacImplementation());
        $tracks = [];
        foreach ($request->audioStreams as $position => $streamIndex) {
            [$ordinal, $track] = self::audioStream($video, $streamIndex);
            $path = sprintf('%s/audio-%d.mp4', $request->workDirectory, $streamIndex);
            if (!is_file($path)) {
                $before = intdiv(100 * count($tracks), count($request->audioStreams));
                $monitor->progress(OfflineEncodeStage::Audio, $before);
                $partial = $path . '.part';
                $result = ProcessExecutor::exec(
                    $command->build($video->source, $track, $ordinal, in_array($streamIndex, $request->copiedAudioStreams, true), $manifest->plan->start(), $duration, $partial, $video->probe->sourceTimestampOrigin, sourceStartTime: $video->sourceStartTime),
                    self::COMMAND_TIMEOUT_SECONDS,
                    $monitor->proceed(...),
                );
                if ($result['code'] !== 0) {
                    @unlink($partial);

                    return $monitor->proceed() ? throw self::commandFailed(sprintf('Audio stream %d failed', $streamIndex), $result['error']) : null;
                }
                if (!@rename($partial, $path)) {
                    throw new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, sprintf('Audio stream %d could not take its name.', $streamIndex));
                }
                $done = intdiv(100 * (count($tracks) + 1), count($request->audioStreams));
                $monitor->progress(OfflineEncodeStage::Audio, $done);
            }
            $tracks[] = new MuxTrack($path, TrackLanguage::code($track->language), TrackLanguage::title($track->title, $track->language), $position === 0);
        }

        return $tracks;
    }

    /**
     * The budget loop of a bitrate or size-mode download, from the bytes of the file's other parts and
     * the audio tracks' packet counts; null for a quality-level download.
     */
    private function rateControl(OfflineEncodeRequest $request, DownloadVideo $video, ChunkManifest $manifest, DownloadFileParts $parts, OfflineEncodeMonitorInterface $monitor): ?DownloadRateControl
    {
        if ($request->rateMode === DownloadRateMode::Quality) {
            return null;
        }
        $audio = array_map(fn (MuxTrack $track): array => [
            'bytes' => (int) filesize($track->path),
            'frames' => $this->muxer->audioPackets($track->path, $monitor->proceed(...)),
        ], $parts->audio);
        $highestBitrate = $video->highestBitrate();
        try {
            return new DownloadRateControl($request->rateMode, $request->rateValue, $manifest->plan, $manifest->plan->frameRate(), $audio, $parts->otherBytes(), highestBitrate: $highestBitrate);
        } catch (InvalidArgumentException $tooSmall) {
            throw new OfflineEncodeFailedException(OfflineEncodeError::TargetExceeded, $tooSmall->getMessage(), $tooSmall);
        }
    }

    /**
     * Encodes a chunk at a rate and closes it under the encode's parameter hash.
     *
     * @param bool $retry whether the chunk replaces the closed last chunk to bring the file under its target
     * @param int $threads the threads the chunk's encode command takes
     * @return bool false when the monitor stopped the encode
     */
    private function chunk(DownloadVideo $video, ChunkManifest $manifest, string $hash, Chunk $chunk, ChunkRate $rate, bool $retry, int $threads, OfflineEncodeMonitorInterface $monitor): bool
    {
        if (!$monitor->proceed()) {
            return false;
        }
        if (!DolbyVisionMetadataCheck::run($this->commands, $video, $chunk, $threads, $monitor->proceed(...))) {
            return false;
        }
        $temporary = $manifest->temporaryPath($chunk->index);
        $result = ProcessExecutor::exec($this->commands->chunk($video, $chunk, $rate, $temporary, $threads), self::COMMAND_TIMEOUT_SECONDS, $monitor->proceed(...));
        if ($result['code'] !== 0) {
            @unlink($temporary);

            return $monitor->proceed() ? throw self::commandFailed(sprintf('Chunk %d failed', $chunk->index), $result['error']) : false;
        }
        try {
            $manifest->close($chunk, $hash, $this->muxer->chunkHeader($temporary, $monitor->proceed(...)), $rate->bitrate, $retry);
        } finally {
            @unlink($temporary);
        }

        return true;
    }

    /**
     * Joins the chunks with the file's other parts, once the source still is the pinned one. A
     * size-mode file more than its tolerance over its target encodes its last chunk again at the rate
     * the budget loop gives, and joins again; the retries count in the manifest, so a resume continues
     * them, until the encode fails with target_exceeded.
     *
     * @return ?int the file's bytes, or null when the monitor stopped the encode
     */
    private function join(DownloadVideo $video, ChunkManifest $manifest, string $hash, DownloadFileParts $parts, ?DownloadRateControl $control, OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): ?int
    {
        $last = $manifest->plan->chunks[array_key_last($manifest->plan->chunks)];
        while (true) {
            $this->source($request);
            $monitor->progress(OfflineEncodeStage::Finishing, 0);
            $this->muxer->join($manifest, $video->encoder->codec, $parts->audio, $parts->subtitles, $video->probe->chapters, $parts->tags, $parts->cover, $request->output, $monitor->proceed(...));
            clearstatcache(true, $request->output);
            $bytes = @filesize($request->output);
            if ($bytes === false || $bytes < 1) {
                throw new RuntimeException('The joined file is missing.');
            }
            $previous = $manifest->chunkBitrate($last->index);
            try {
                $retry = $control === null || $previous === null
                    ? null
                    : $control->retryRate(ChunkRate::average($request->rateMode, $previous), $manifest->chunkBytes($last->index), $bytes, $manifest->retries());
            } catch (DownloadJoinFailure $exceeded) {
                $manifest->forgetRetries();
                throw $exceeded;
            }
            if ($retry === null) {
                $monitor->progress(OfflineEncodeStage::Finishing, 100);

                return $bytes;
            }
            if (!$this->chunk($video, $manifest, $hash, $last, $retry, true, $request->threads, $monitor)) {
                return null;
            }
        }
    }

    /**
     * Each selected audio track's predicted file: copied at its own rate, or converted at the AAC
     * rate for its channels, with one packet per AAC frame.
     *
     * @return list<array{bytes: int, frames: int}>
     */
    private function audioEstimate(OfflineEstimateRequest $request, DownloadVideo $video, float $duration, OfflineEncodeMonitorInterface $monitor): array
    {
        return array_map(function (int $streamIndex) use ($request, $video, $duration, $monitor): array {
            [$ordinal, $track] = self::audioStream($video, $streamIndex);
            $copied = DownloadAudioCommand::copies($track, in_array($streamIndex, $request->copiedAudioStreams, true))
                ? $this->audioRate->of($video, $track, $ordinal, $duration, $monitor->proceed(...))
                : null;

            return [
                'bytes' => (int) round(($copied ?? DownloadAudio::aacBitrate($track->channels)) * $duration / 8),
                'frames' => (int) ceil($duration * ($track->sampleRate > 0 ? $track->sampleRate : 48_000) / self::AAC_FRAME_SAMPLES),
            ];
        }, $request->audioStreams);
    }

    /** @return array{int, AudioStreamInfo} the track's ordinal among the source's audio streams, and the track */
    private static function audioStream(DownloadVideo $video, int $streamIndex): array
    {
        $ordinal = array_find_key($video->probe->audioStreams, static fn (AudioStreamInfo $track): bool => $track->streamIndex === $streamIndex);

        return $ordinal === null
            ? throw new OfflineEncodeFailedException(OfflineEncodeError::SourceChanged, sprintf('The source has no audio stream %d.', $streamIndex))
            : [$ordinal, $video->probe->audioStreams[$ordinal]];
    }

    private static function qualityRate(DownloadVideo $video, int $level): ChunkRate
    {
        try {
            return QualityLevels::rate($video, $level);
        } catch (InvalidArgumentException $missing) {
            throw new OfflineEncodeFailedException(OfflineEncodeError::EncoderUnavailable, $missing->getMessage(), $missing);
        }
    }

    private function aacImplementation(): AacImplementation
    {
        $implementation = AacImplementation::from((string) $this->settings->get(TranscodeSettingDefinitions::AAC_IMPLEMENTATION));
        $this->aacProbe->assertAvailable($implementation);

        return $implementation;
    }

    private static function commandFailed(string $what, string $error): OfflineEncodeFailedException
    {
        return self::failure(new RuntimeException($what . ': ' . trim($error)));
    }

    private static function failure(Exception $failure): OfflineEncodeFailedException
    {
        $detail = $failure->getMessage();

        return new OfflineEncodeFailedException(match (true) {
            $failure instanceof DownloadJoinFailure && $failure->error === DownloadJoinError::TargetExceeded => OfflineEncodeError::TargetExceeded,
            $failure instanceof LocalProcessTimeoutException || ProcessExecutor::reachedDeadline($detail) => OfflineEncodeError::RunTimeExceeded,
            preg_match(self::DISK_FULL, $detail) === 1 => OfflineEncodeError::ServerStorageFull,
            default => OfflineEncodeError::EncodeFailed,
        }, $detail, $failure);
    }
}
