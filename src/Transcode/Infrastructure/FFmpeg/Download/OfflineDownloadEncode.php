<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\AacImplementation;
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
 * Each chunk takes the same rate: the quality level's constant-quality value, or the mode's average
 * rate, with no budget carried across chunks. The file carries the selected audio tracks and the
 * source's chapters.
 */
final readonly class OfflineDownloadEncode
{
    private const int COMMAND_TIMEOUT_SECONDS = 4 * 3600;
    private const int PROBE_TIMEOUT_SECONDS = 120;
    private const string DEADLINE = 'Native execution deadline exceeded.';

    private const array MIDDLE_QUALITY = ['libx264' => 23.0, 'libx265' => 28.0, 'libsvtav1' => 35.0];
    private const int MIDDLE_LEVEL = 3;
    private const float LEVEL_STEP = 3.0;

    public function __construct(
        private VideoPortInterface $videos,
        private SystemSettingsPortInterface $settings,
        private AacImplementationProbe $aacProbe,
        private ChunkPlanner $planner,
        private DownloadCommandBuilder $commands,
        private OfflineMuxer $muxer,
        private HdrSideDataProbe $sideData,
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
        $source = $this->source($request);
        $input = VideoSourceInput::of($source);
        $bitDepth = $request->keepHdr ? 10 : 8;
        $encoder = self::encoder($request, $qualified, $bitDepth);
        $monitor->encoderChosen($encoder->encoder, $qualified->ffmpegBuild ?? '');
        if (!$monitor->proceed()) {
            return null;
        }
        if (!is_dir($request->workDirectory) && !@mkdir($request->workDirectory, 0750, true) && !is_dir($request->workDirectory)) {
            throw new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, 'The download\'s work directory could not be created.');
        }
        $probe = $this->probe($input, $monitor);
        if ($probe === null) {
            return null;
        }
        $video = $this->video($input, $probe, $encoder, $bitDepth, $request);
        $manifest = ChunkManifest::load($request->workDirectory) ?? $this->plan($video, $request->workDirectory, $monitor);
        if ($manifest === null) {
            return null;
        }
        $duration = $manifest->plan->frames() / $probe->framerate;
        $tracks = $this->audio($request, $video, $manifest, $duration, $monitor);
        if ($tracks === null || !$this->chunks($video, $manifest, $request, $monitor)) {
            return null;
        }
        $monitor->progress(OfflineEncodeStage::Finishing, 0);
        try {
            $this->muxer->join($manifest, $encoder->codec, $tracks, [], $probe->chapters, [], null, $request->output, $monitor->proceed(...));
        } catch (DownloadJoinFailure $failure) {
            return $monitor->proceed() ? throw self::failed($failure->getMessage(), $failure) : null;
        }
        $bytes = @filesize($request->output);
        if ($bytes === false || $bytes < 1) {
            throw new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, 'The joined file is missing.');
        }
        $monitor->progress(OfflineEncodeStage::Finishing, 100);

        return $bytes;
    }

    /**
     * The source as the catalog resolves it inside its library, checked against the download's pin: a
     * file whose size or modification time moved changed, as did a source the catalog hashes anew.
     */
    private function source(OfflineEncodeRequest $request): VideoSourceMetadata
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

    /**
     * A software encoder the media worker qualified for the codec at the bit depth in the rate mode:
     * the pinned one when it still qualifies. Hardware encoders make no downloads until their family
     * is measured.
     */
    private static function encoder(OfflineEncodeRequest $request, ?QualifiedDownloadEncoders $qualified, int $bitDepth): DownloadEncoder
    {
        $candidates = array_values(array_filter(
            $qualified === null ? [] : $qualified->encoders,
            static fn (DownloadEncoder $encoder): bool => $encoder->codec === $request->videoCodec
                && $encoder->accelerator === HardwareAccelerator::None
                && isset($encoder->controls[$bitDepth][$request->rateMode->value]),
        ));

        return array_find($candidates, static fn (DownloadEncoder $encoder): bool => $encoder->encoder === $request->pinnedEncoder)
            ?? $candidates[0]
            ?? throw new OfflineEncodeFailedException(OfflineEncodeError::EncoderUnavailable, sprintf(
                'No qualified encoder makes %d-bit %s in the %s mode.',
                $bitDepth,
                $request->videoCodec,
                $request->rateMode->value,
            ));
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

    private function video(VideoSourceInput $input, VideoProbeResult $probe, DownloadEncoder $encoder, int $bitDepth, OfflineEncodeRequest $request): DownloadVideo
    {
        try {
            $tier = $request->resolution === QualityTier::SOURCE ? null : QualityTier::fromString($request->resolution);

            return new DownloadVideo($input, $probe, $this->sideData->probe($input), $encoder, $bitDepth, $request->keepHdr, $tier, sourceStartTime: $probe->containerStartTime);
        } catch (InvalidArgumentException|RuntimeException $refusal) {
            throw self::failed($refusal->getMessage(), $refusal);
        }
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
            $ordinal = array_find_key($video->probe->audioStreams, static fn ($track): bool => $track->streamIndex === $streamIndex);
            if ($ordinal === null) {
                throw new OfflineEncodeFailedException(OfflineEncodeError::SourceChanged, sprintf('The source has no audio stream %d.', $streamIndex));
            }
            $track = $video->probe->audioStreams[$ordinal];
            $path = sprintf('%s/audio-%d.mp4', $request->workDirectory, $streamIndex);
            if (!is_file($path)) {
                $partial = $path . '.part';
                $result = ProcessExecutor::exec(
                    $command->build($video->source, $track, $ordinal, ['aac'], $manifest->plan->start(), $duration, $partial, $video->probe->sourceTimestampOrigin, sourceStartTime: $video->sourceStartTime),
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

    /** Encodes and closes each chunk the manifest does not hold under this encode's parameters. */
    private function chunks(DownloadVideo $video, ChunkManifest $manifest, OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): bool
    {
        $hash = $this->commands->parameterHash($video);
        $rate = self::rate($video, $request, $manifest->plan->frames() / $video->probe->framerate);
        $frames = $manifest->plan->frames();
        foreach ($manifest->remaining($hash) as $chunk) {
            if (!$monitor->proceed()) {
                return false;
            }
            $temporary = $manifest->temporaryPath($chunk->index);
            $result = ProcessExecutor::exec($this->commands->chunk($video, $chunk, $rate, $temporary, $request->threads), self::COMMAND_TIMEOUT_SECONDS, $monitor->proceed(...));
            if ($result['code'] !== 0) {
                @unlink($temporary);

                return $monitor->proceed() ? throw self::commandFailed(sprintf('Chunk %d failed', $chunk->index), $result['error']) : false;
            }
            try {
                $manifest->close($chunk, $hash, $this->muxer->chunkHeader($temporary, $monitor->proceed(...)));
            } catch (DownloadJoinFailure $failure) {
                @unlink($temporary);

                return $monitor->proceed() ? throw self::failed($failure->getMessage(), $failure) : false;
            }
            $closed = $frames - array_sum(array_map(static fn (Chunk $open): int => $open->frames, $manifest->remaining($hash)));
            $monitor->progress(OfflineEncodeStage::Video, intdiv(100 * $closed, $frames));
        }

        return true;
    }

    private static function rate(DownloadVideo $video, OfflineEncodeRequest $request, float $duration): ChunkRate
    {
        return match ($request->rateMode) {
            DownloadRateMode::Quality => ChunkRate::quality(max(0.0, (self::MIDDLE_QUALITY[$video->encoder->encoder] ?? throw new OfflineEncodeFailedException(
                OfflineEncodeError::EncoderUnavailable,
                sprintf('%s has no quality levels.', $video->encoder->encoder),
            )) + (self::MIDDLE_LEVEL - $request->rateValue) * self::LEVEL_STEP)),
            DownloadRateMode::Bitrate => ChunkRate::average(DownloadRateMode::Bitrate, $request->rateValue),
            DownloadRateMode::Size => ChunkRate::average(DownloadRateMode::Size, max(1, (int) ($request->rateValue * 8 / max(1.0, $duration)))),
        };
    }

    private function aacImplementation(): AacImplementation
    {
        $implementation = AacImplementation::from((string) $this->settings->get(TranscodeSettingDefinitions::AAC_IMPLEMENTATION));
        $this->aacProbe->assertAvailable($implementation);

        return $implementation;
    }

    private static function commandFailed(string $what, string $error): OfflineEncodeFailedException
    {
        return str_contains($error, self::DEADLINE)
            ? new OfflineEncodeFailedException(OfflineEncodeError::RunTimeExceeded, $what . ': ' . trim($error))
            : new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, $what . ': ' . trim($error));
    }

    private static function failed(string $detail, Throwable $previous): OfflineEncodeFailedException
    {
        return new OfflineEncodeFailedException(OfflineEncodeError::EncodeFailed, $detail, $previous);
    }
}
