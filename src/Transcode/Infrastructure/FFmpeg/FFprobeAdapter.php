<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use App\Transcode\Application\Exception\UnsupportedMediaContainerException;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Application\DTO\AudioProbeResult;
use App\Transcode\Application\Port\AudioProbePortInterface;
use App\Transcode\Application\Port\VideoProbePortInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class FFprobeAdapter implements AudioProbePortInterface, VideoProbePortInterface
{
    /** For a probe that reads the head of a file. */
    private const int TIMEOUT_SECONDS = 60;

    /** For one that reads the whole file, as the digest of its audio does. */
    private const int COUNT_TIMEOUT_SECONDS = 900;

    /** The end of ffprobe's error text a failure reports. */
    private const int ERROR_REPORT_BYTES = 2000;

    public function __construct(
        private readonly JsonEncoder $jsonEncoder,
        private readonly string $ffprobePath = '/usr/bin/ffprobe',
    ) {
    }

    public function probeVideo(string $sourcePath): VideoProbeResult
    {
        return VideoProbeResult::fromProbeOutput($this->probe(
            $sourcePath,
            MediaKind::Video,
            FFprobeArguments::video(VideoSourceInput::file($sourcePath), $this->ffprobePath),
        ));
    }

    /**
     * Reads the same entries through the same input clause as the worker's runtime probe of the title,
     * so a presentation derived from the stored probe matches the one the worker derives. The disc
     * demuxers report formats such as `dvdvideo` under a backup name the container table does not
     * know, so the result is not checked against that table.
     */
    public function probeDiscTitle(string $sourcePath, DiscTitle $title): VideoProbeResult
    {
        $source = VideoSourceInput::disc($sourcePath, $title);
        $probe = FFprobeArguments::video($source, $this->ffprobePath)
            |> (static fn(array $arguments): array => DiscInputConfinement::command($arguments, $source))
            |> (fn(array $arguments): array => $this->execute($sourcePath, $arguments))
            |> VideoProbeResult::fromProbeOutput(...);
        if ($probe->videoStreamIndex === null) {
            throw new RuntimeException(sprintf('Disc title %s has no video stream.', $title->key()));
        }

        return $probe;
    }

    public function probeAudio(string $sourcePath): AudioProbeResult
    {
        $probe = $this->probe($sourcePath, MediaKind::Audio, FFprobeArguments::audio($sourcePath, $this->ffprobePath));
        $result = AudioProbeResult::fromProbeOutput($probe);
        if (!$result->lengthIsEstimated()) {
            return $result;
        }
        $count = $this->execute(
            $sourcePath,
            FFprobeArguments::audioPacketCount($sourcePath, $result->streamIndex, $this->ffprobePath),
            self::COUNT_TIMEOUT_SECONDS,
        );

        return AudioProbeResult::fromProbeOutput($probe, (int) ($count['streams'][0]['nb_read_packets'] ?? 0));
    }

    /**
     * A probe that succeeds is checked against the container table as well, so the whitelist is not
     * the only barrier.
     *
     * @param list<string> $arguments
     * @return array<string, mixed>
     */
    private function probe(string $sourcePath, MediaKind $kind, array $arguments): array
    {
        $probe = $this->execute($sourcePath, $arguments);
        $format = $probe['format']['format_name'] ?? null;
        if (!is_string($format) || MediaContainer::identify($kind, $format, pathinfo($sourcePath, PATHINFO_EXTENSION)) === null) {
            throw new UnsupportedMediaContainerException(is_string($format) ? $format : null);
        }

        return $probe;
    }

    /**
     * FFmpeg refuses a demuxer outside the input's whitelist before ffprobe prints anything, and
     * names the refused demuxer in its error line.
     *
     * @param list<string> $arguments
     * @return array<string, mixed>
     * @throws MediaProbeTimeoutException
     */
    private function execute(string $sourcePath, array $arguments, int $timeoutSeconds = self::TIMEOUT_SECONDS): array
    {
        if (!file_exists($sourcePath)) {
            throw new InvalidArgumentException(sprintf('Source file does not exist: %s', $sourcePath));
        }

        try {
            $result = ProcessExecutor::exec($arguments, $timeoutSeconds);
        } catch (LocalProcessTimeoutException $timeout) {
            throw new MediaProbeTimeoutException($timeout->getMessage(), previous: $timeout);
        }

        if ($result['code'] !== 0) {
            if (ProcessExecutor::reachedDeadline($result['error'])) {
                throw new MediaProbeTimeoutException(sprintf('ffprobe was not done after %d seconds.', $timeoutSeconds));
            }
            if (preg_match('/\[([\w,]+) @ 0x[0-9a-f]+\] Format not on whitelist/', $result['error'], $refused) === 1) {
                throw new UnsupportedMediaContainerException($refused[1]);
            }
            throw new RuntimeException(sprintf(
                'ffprobe failed with code %d: %s',
                $result['code'],
                substr($result['output'] . $result['error'], -self::ERROR_REPORT_BYTES) |> trim(...),
            ));
        }

        return $this->jsonEncoder->decode($result['output'], 'json');
    }
}
