<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Swoole;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\HLS\WebVttTimeline;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/** Polls source probes and generation-scoped subtitles owned by execution. */
final class TranscodeProcessPool
{
    /** @var array<string, array{handle: NativeExecutionHandle, output: ?string, subtitleStartTime: float}> */
    private array $attempts = [];

    /** @var array<string, array{argv:list<string>, timeout:int, output:?string, subtitleStartTime:float}> */
    private array $pending = [];

    public function __construct(
        private readonly NativeExecutionClientInterface $client,
        private readonly LoggerInterface $logger,
        private readonly JsonEncoder $jsonEncoder,
        private readonly DeploymentProfile $deploymentProfile,
        private readonly string $ffprobePath = '/usr/bin/ffprobe',
        private readonly string $ffmpegPath = '/usr/bin/ffmpeg',
    ) {}

    public function isRunning(): bool
    {
        if (($this->client->handshake()['ready'] ?? null) !== true) {
            throw new NativeExecutionException('Media native execution peer is not ready.');
        }
        return true;
    }

    public function probeVideo(TranscodeJob $job, VideoSourceInput $source, int $generation): string
    {
        $key = sprintf('probe_video:%s:%d', $job->getId()->toString(), $generation);
        $this->submit($key, DiscInputConfinement::command(FFprobeArguments::video($source, $this->ffprobePath), $source), 60);
        return $key;
    }

    public function probePublishedPresentation(TranscodeJob $job, string $manifestPath, int $generation): string
    {
        $key = sprintf('probe_presentation:%s:%d', $job->getId()->toString(), $generation);
        $this->submit($key, FFprobeArguments::publishedPresentation($manifestPath, $this->ffprobePath), 60);
        return $key;
    }

    public function probeVideoPackets(
        TranscodeJob $job,
        VideoSourceInput $source,
        int $streamIndex,
        int $generation,
        float $start,
        float $end,
    ): string {
        $key = sprintf('video_packets:%s:%d', $job->getId()->toString(), $generation);
        $this->submit($key, DiscInputConfinement::command(FFprobeArguments::videoPackets($source, $streamIndex, $start, $end, $this->ffprobePath), $source), 2);

        return $key;
    }

    public function probeCopyKeyframes(TranscodeJob $job, VideoSourceInput $source, int $streamIndex, int $generation): string
    {
        $key = sprintf('copy_keyframes:%s:%d', $job->getId()->toString(), $generation);
        // Only keyframes reach the output, about 58 bytes each: the listing fits the native output
        // bound up to some 18,000 keyframes; past that the copy session fails with the bound as its reason.
        $this->submit($key, $this->keyframeListing($source, $streamIndex), 3600);
        return $key;
    }

    /** The keyframe a Blu-ray title starts on when it is read from an entry point's byte offset. */
    public function probeCopyEntryKeyframe(TranscodeJob $job, VideoSourceInput $source, int $streamIndex, int $generation, int $offset): string
    {
        $key = sprintf('copy_entry_keyframe:%s:%d', $job->getId()->toString(), $generation);
        $this->submit($key, $this->keyframeListing($source, $streamIndex, $offset), 30);

        return $key;
    }

    /**
     * A framecrc listing of a video stream's keyframes on the source's clock, from the source's start or
     * only the first one read from a byte offset. The noise bitstream filter drops every non-key packet
     * before framecrc, so nothing is decoded.
     *
     * @return list<string>
     */
    private function keyframeListing(VideoSourceInput $source, int $streamIndex, ?int $offset = null): array
    {
        return DiscInputConfinement::command([$this->ffmpegPath, '-nostdin', '-loglevel', 'error', '-nostats', '-threads', '1', '-copyts',
            ...($offset === null ? [] : ['-skip_initial_bytes', (string) $offset]),
            ...FFmpegArguments::videoSourceClause($source),
            '-map', '0:' . $streamIndex, '-c', 'copy', '-bsf:v', 'noise=drop=not(key)',
            ...($offset === null ? [] : ['-frames:v', '1']),
            '-f', 'framecrc', '-'], $source);
    }

    public function extractSubtitles(TranscodeJob $job, VideoSourceInput $source, int $streamIndex, string $outputPath, int $generation, float $startTime = 0.0, ?float $sourceTimestampOrigin = null): string
    {
        if ($streamIndex < 0 || $startTime < 0 || !is_finite($startTime)) {
            throw new \InvalidArgumentException('Invalid subtitle stream index or start time.');
        }
        $directory = dirname($outputPath);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create subtitle output directory.');
        }
        $key = sprintf('extract_subtitles:%s:%d:s%d', $job->getId()->toString(), $generation, $streamIndex);
        $argv = DiscInputConfinement::command(
            FFmpegArguments::subtitleExtraction($source, $streamIndex, $outputPath . '.part', $sourceTimestampOrigin, $this->ffmpegPath),
            $source,
            [$directory],
        );
        $this->submit($key, $argv, 120, $outputPath, $startTime);
        return $key;
    }

    /** @return array{data: string, status: string}|null */
    public function readResult(string $key): ?array
    {
        if (isset($this->pending[$key])) {
            return null;
        }
        $attempt = $this->attempts[$key] ?? throw new \LogicException('Unknown media helper result key.');
        $status = $this->client->inspect($attempt['handle']);
        if ($status['state'] === 'running') {
            return null;
        }
        if ($status['state'] !== 'exited') {
            throw new NativeExecutionException('Media helper outcome is unconfirmed.');
        }
        if (!$this->client->release($attempt['handle'])) {
            throw new NativeExecutionException('Media helper release is unconfirmed.');
        }
        unset($this->attempts[$key]);
        $this->startPending();
        if ($status['exitCode'] !== 0) {
            if ($attempt['output'] !== null) {
                @unlink($attempt['output'] . '.part');
            }
            $reason = ProcessExecutor::errorText((string) ($status['stderr'] ?? ''), $status['error'] ?? null);

            return ['status' => 'error', 'data' => $reason !== '' ? $reason : 'Media helper failed.'];
        }
        if ($attempt['output'] !== null) {
            $temporary = $attempt['output'] . '.part';
            $stream = @fopen($temporary, 'rb');
            $header = $stream === false ? false : fread($stream, 6);
            if ($stream !== false) {
                fclose($stream);
            }
            if ($header !== 'WEBVTT') {
                @unlink($temporary);
                return ['status' => 'error', 'data' => 'Subtitle helper did not publish valid WebVTT.'];
            }
            $rebased = $temporary . '.rebased';
            try {
                new WebVttTimeline()->rebase($temporary, $rebased, $attempt['subtitleStartTime']);
                if (!rename($rebased, $attempt['output'])) {
                    throw new \RuntimeException('Subtitle timeline could not be published.');
                }
            } catch (\RuntimeException $error) {
                return ['status' => 'error', 'data' => $error->getMessage()];
            } finally {
                @unlink($temporary);
                @unlink($rebased);
            }
        }
        return ['status' => 'ok', 'data' => $attempt['output'] === null ? $status['stdout'] : $this->jsonEncoder->encode([
            'success' => true, 'output_path' => $attempt['output'],
        ], 'json')];
    }

    /** Retire outstanding probes even when cancellation interrupts their polling. */
    public function shutdown(): void
    {
        $this->pending = [];
        $spawner = new NativeProcessSpawner($this->client);
        $failure = null;
        foreach ($this->attempts as $key => $attempt) {
            try {
                $spawner->signal($attempt['handle'], 'stop');
                $spawner->close($attempt['handle']);
                unset($this->attempts[$key]);
                if ($attempt['output'] !== null) {
                    @unlink($attempt['output'] . '.part');
                }
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @param list<string> $argv */
    private function submit(string $key, array $argv, int $timeout, ?string $output = null, float $subtitleStartTime = 0.0): void
    {
        if (isset($this->attempts[$key]) || isset($this->pending[$key])) {
            return;
        }
        if (count($this->attempts) + count($this->pending) >= 8) {
            throw new NativeExecutionException('Media helper capacity is exhausted.', false);
        }
        $this->pending[$key] = ['argv' => $argv, 'timeout' => $timeout, 'output' => $output, 'subtitleStartTime' => $subtitleStartTime];
        $this->startPending();
    }

    private function startPending(): void
    {
        while ($this->pending !== [] && count($this->attempts) < $this->deploymentProfile->mediaHelperLimit()) {
            $key = array_key_first($this->pending);
            $pending = $this->pending[$key];
            $this->logger->debug('Submitting remote media helper', ['key' => $key]);
            $handle = $this->client->submit($pending['argv'], $pending['timeout']);
            $this->attempts[$key] = ['handle' => $handle, 'output' => $pending['output'], 'subtitleStartTime' => $pending['subtitleStartTime']];
            unset($this->pending[$key]);
        }
    }
}
