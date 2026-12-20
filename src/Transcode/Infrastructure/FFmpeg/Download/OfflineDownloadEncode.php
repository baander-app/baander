<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\OfflineEstimate;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * A download's encode in its media child: the source checked against its pin, the audio tracks once
 * each, the video chunk by chunk, then the join. Every command asks the monitor whether to go on,
 * and a stopped encode keeps the closed chunks and audio tracks in the work directory, so the next
 * run resumes from them; a chunk closed under another encoder's parameters is encoded again.
 *
 * A quality-level download encodes every chunk at its level's constant-quality value. The bitrate
 * and size modes run the budget loop, which sets each chunk's rate from the bytes the closed chunks
 * and the audio tracks took; a size-mode file over its target encodes its last chunk again. The
 * file carries the selected audio tracks and the source's chapters.
 *
 * A quality-level estimate checks the source the same way and measures sample encodes with the
 * download's encoder and settings; the audio's bytes are predicted from its rates.
 */
final readonly class OfflineDownloadEncode
{
    private const array COPIED_AUDIO_CODECS = ['aac'];

    private const int COMMAND_TIMEOUT_SECONDS = 4 * 3600;
    private const int PROBE_TIMEOUT_SECONDS = 120;
    private const string DEADLINE = 'Native execution deadline exceeded.';

    private const int AAC_FRAME_SAMPLES = 1024;

    public function __construct(
        private VideoPortInterface $videos,
        private SystemSettingsPortInterface $settings,
        private AacImplementationProbe $aacProbe,
        private ChunkPlanner $planner,
        private DownloadCommandBuilder $commands,
        private OfflineMuxer $muxer,
        private HdrSideDataProbe $sideData,
        private SampleEncoder $samples,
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
        $video = $this->prepare($request, $request->rateMode, $monitor, $qualified);
        if ($video === null) {
            return null;
        }
        $manifest = ChunkManifest::load($request->workDirectory) ?? $this->plan($video, $request->workDirectory, $monitor);
        if ($manifest === null) {
            return null;
        }
        $duration = $manifest->plan->frames() / $video->probe->framerate;
        $tracks = $this->audio($request, $video, $manifest, $duration, $monitor);
        $control = $tracks === null ? null : $this->rateControl($request, $video, $manifest, $tracks, $monitor);
        if ($tracks === null || $control === false) {
            return null;
        }
        $video = $control === null ? $video : $video->withPeakBitrate($control->peakBitrate());
        $hash = $this->commands->parameterHash($video);
        $quality = $control === null ? self::qualityRate($video, $request->rateValue) : null;
        foreach ($manifest->remaining($hash) as $chunk) {
            $rate = $quality ?? $control->chunkRate($chunk, $manifest->remaining($hash), $manifest->closedBytes($hash));
            if (!$this->chunk($video, $manifest, $hash, $chunk, $rate, false, $request->threads, $monitor)) {
                return null;
            }
            $closed = $manifest->plan->frames() - array_sum(array_map(static fn (Chunk $open): int => $open->frames, $manifest->remaining($hash)));
            $monitor->progress(OfflineEncodeStage::Video, intdiv(100 * $closed, $manifest->plan->frames()));
        }

        return $this->join($video, $manifest, $hash, $tracks, $control, $request, $monitor);
    }

    /**
     * @return ?OfflineEstimate null when the monitor stopped the estimate
     *
     * @throws OfflineEncodeFailedException
     */
    public function estimate(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor, ?QualifiedDownloadEncoders $qualified): ?OfflineEstimate
    {
        $video = $this->prepare($request, DownloadRateMode::Quality, $monitor, $qualified);
        if ($video === null) {
            return null;
        }
        $rate = self::qualityRate($video, $request->level);
        try {
            $measured = $this->samples->measure($video, $request->sourceHash, $rate, $request->model, $request->workDirectory, $monitor, $request->threads, $qualified?->libplaceboDevice());
        } catch (RuntimeException $failure) {
            return $monitor->proceed() ? throw self::failure($failure->getMessage(), $failure) : null;
        }
        if ($measured === null) {
            return null;
        }
        $audio = $this->audioEstimate($request, $video, $measured->frames / $video->probe->framerate);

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
     * A software encoder the media worker qualified for the codec at the bit depth in the rate mode,
     * and fed by the libplacebo device when one filters the picture: the pinned one when it still
     * qualifies, otherwise the first qualified. Hardware encoders make no downloads until their
     * family is measured.
     */
    public static function chooseEncoder(?QualifiedDownloadEncoders $qualified, string $codec, int $bitDepth, DownloadRateMode $mode, ?string $pinned = null, ?LibplaceboDevice $device = null): ?DownloadEncoder
    {
        $candidates = array_values(array_filter(
            $qualified === null ? [] : $qualified->encoders,
            static fn (DownloadEncoder $encoder): bool => $encoder->codec === $codec
                && $encoder->accelerator === HardwareAccelerator::None
                && $encoder->covers($bitDepth, $mode)
                && ($device === null || $device->feeds($encoder->encoder, $bitDepth)),
        ));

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
        try {
            $picture = $this->sideData->probe($input);
            $tier = $request->resolution === QualityTier::SOURCE ? null : QualityTier::fromString($request->resolution);
        } catch (InvalidArgumentException|RuntimeException $refusal) {
            throw self::failed($refusal->getMessage(), $refusal);
        }
        $bitDepth = DownloadEncoder::outputBitDepth($request->videoCodec, $request->keepHdr ? 10 : 8);
        [$encoder, $device] = self::encoderAndDevice($qualified, $request->videoCodec, $bitDepth, $mode, $request->pinnedEncoder, $picture, $probe, $request->keepHdr, $tier);
        $monitor->encoderChosen($encoder->encoder, $qualified->ffmpegBuild ?? '');
        if (!$monitor->proceed()) {
            return null;
        }
        if (!is_dir($request->workDirectory) && !@mkdir($request->workDirectory, 0750, true) && !is_dir($request->workDirectory)) {
            throw new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, 'The download\'s work directory could not be created.');
        }
        try {
            return new DownloadVideo($input, $probe, $picture, $encoder, $bitDepth, $request->keepHdr, $tier, sourceStartTime: $probe->containerStartTime, libplacebo: $device);
        } catch (InvalidArgumentException $refusal) {
            throw self::failed($refusal->getMessage(), $refusal);
        }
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
            throw self::failed('ffprobe wrote an unreadable probe of the source.', $error);
        }

        return VideoProbeResult::fromProbeOutput(is_array($raw) ? $raw : []);
    }

    private function plan(DownloadVideo $video, string $workDirectory, OfflineEncodeMonitorInterface $monitor): ?ChunkManifest
    {
        try {
            return ChunkManifest::create($workDirectory, $this->planner->plan($video->source, $video->probe->sourceTimestampOrigin, $workDirectory, $monitor->proceed(...)));
        } catch (RuntimeException $failure) {
            return $monitor->proceed() ? throw self::failed($failure->getMessage(), $failure) : null;
        }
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
                    $command->build($video->source, $track, $ordinal, self::COPIED_AUDIO_CODECS, $manifest->plan->start(), $duration, $partial, $video->probe->sourceTimestampOrigin, sourceStartTime: $video->sourceStartTime),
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
            }
            $tracks[] = new MuxTrack($path, $track->language, $track->title, $position === 0);
            $done = intdiv(100 * count($tracks), count($request->audioStreams));
            $monitor->progress(OfflineEncodeStage::Audio, $done);
        }

        return $tracks;
    }

    /**
     * The budget loop of a bitrate or size-mode download, from the audio files' bytes and packet
     * counts; null for a quality-level download.
     *
     * @param list<MuxTrack> $tracks
     * @return DownloadRateControl|false|null false when the monitor stopped the encode
     */
    private function rateControl(OfflineEncodeRequest $request, DownloadVideo $video, ChunkManifest $manifest, array $tracks, OfflineEncodeMonitorInterface $monitor): DownloadRateControl|false|null
    {
        if ($request->rateMode === DownloadRateMode::Quality) {
            return null;
        }
        try {
            $audio = array_map(fn (MuxTrack $track): array => [
                'bytes' => (int) filesize($track->path),
                'frames' => $this->muxer->audioPackets($track->path, $monitor->proceed(...)),
            ], $tracks);
        } catch (DownloadJoinFailure $failure) {
            return $monitor->proceed() ? throw self::failed($failure->getMessage(), $failure) : false;
        }
        try {
            return new DownloadRateControl($request->rateMode, $request->rateValue, $manifest->plan, $video->probe->framerate, $audio);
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
        try {
            if (!DolbyVisionMetadataCheck::run($this->commands, $video, $chunk, $threads, $monitor->proceed(...))) {
                return false;
            }
        } catch (RuntimeException $failure) {
            throw self::failure($failure->getMessage(), $failure);
        }
        $temporary = $manifest->temporaryPath($chunk->index);
        $result = ProcessExecutor::exec($this->commands->chunk($video, $chunk, $rate, $temporary, $threads), self::COMMAND_TIMEOUT_SECONDS, $monitor->proceed(...));
        if ($result['code'] !== 0) {
            @unlink($temporary);

            return $monitor->proceed() ? throw self::commandFailed(sprintf('Chunk %d failed', $chunk->index), $result['error']) : false;
        }
        try {
            $manifest->close($chunk, $hash, $this->muxer->chunkHeader($temporary, $monitor->proceed(...)), $rate->bitrate, $retry);
        } catch (DownloadJoinFailure $failure) {
            @unlink($temporary);

            return $monitor->proceed() ? throw self::failed($failure->getMessage(), $failure) : false;
        }

        return true;
    }

    /**
     * Joins the chunks with the audio tracks. A size-mode file more than its tolerance over its
     * target encodes its last chunk again at the rate the budget loop gives, and joins again; the
     * retries count in the manifest, so a resume continues them.
     *
     * @param list<MuxTrack> $tracks
     * @return ?int the file's bytes, or null when the monitor stopped the encode
     */
    private function join(DownloadVideo $video, ChunkManifest $manifest, string $hash, array $tracks, ?DownloadRateControl $control, OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): ?int
    {
        $last = $manifest->plan->chunks[array_key_last($manifest->plan->chunks)];
        while (true) {
            $monitor->progress(OfflineEncodeStage::Finishing, 0);
            try {
                $this->muxer->join($manifest, $video->encoder->codec, $tracks, [], $video->probe->chapters, [], null, $request->output, $monitor->proceed(...));
                clearstatcache(true, $request->output);
                $bytes = @filesize($request->output);
                if ($bytes === false || $bytes < 1) {
                    throw new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, 'The joined file is missing.');
                }
                $previous = $manifest->chunkBitrate($last->index);
                $retry = $control === null || $previous === null
                    ? null
                    : $control->retryRate(ChunkRate::average($request->rateMode, $previous), $manifest->chunkBytes($last->index), $bytes, $manifest->retries());
            } catch (DownloadJoinFailure $failure) {
                return $monitor->proceed() ? throw self::failed($failure->getMessage(), $failure) : null;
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
    private function audioEstimate(OfflineEstimateRequest $request, DownloadVideo $video, float $duration): array
    {
        return array_map(static function (int $streamIndex) use ($video, $duration): array {
            $track = self::audioStream($video, $streamIndex)[1];
            $copied = in_array($track->codec, self::COPIED_AUDIO_CODECS, true) && $track->bitrate > 0;
            $bitrate = $copied ? $track->bitrate : DownloadAudioCommand::aacBitrate($track->channels);

            return [
                'bytes' => (int) round($bitrate * $duration / 8),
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
        return self::failure($what . ': ' . trim($error));
    }

    private static function failure(string $detail, ?Throwable $previous = null): OfflineEncodeFailedException
    {
        return new OfflineEncodeFailedException(
            str_contains($detail, self::DEADLINE) ? OfflineEncodeError::RunTimeExceeded : OfflineEncodeError::EncodeFailed,
            $detail,
            $previous,
        );
    }

    private static function failed(string $detail, Throwable $previous): OfflineEncodeFailedException
    {
        $exceeded = $previous instanceof DownloadJoinFailure && $previous->error === DownloadJoinError::TargetExceeded;

        return new OfflineEncodeFailedException($exceeded ? OfflineEncodeError::TargetExceeded : OfflineEncodeError::EncodeFailed, $detail, $previous);
    }
}
