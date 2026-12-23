<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;

/**
 * The rate a copied audio track takes in a file: the one its container states, or, because Matroska
 * states none for most codecs, the rate of its packets in STRETCHES stretches of the title.
 */
final readonly class CopiedAudioRate
{
    private const int STRETCHES = 5;

    private const int STRETCH_SECONDS = 20;

    private const int TIMEOUT_SECONDS = 300;

    public function __construct(private string $ffprobePath = '/usr/bin/ffprobe')
    {
    }

    /**
     * @param int $ordinal the track's ordinal among the source's audio streams
     * @param float $duration the title's length in seconds
     * @param callable(): bool $continue asked while ffprobe runs; false stops it
     * @return ?int in bits per second; null when neither the container nor the packets state one
     */
    public function of(DownloadVideo $video, AudioStreamInfo $track, int $ordinal, float $duration, callable $continue): ?int
    {
        // A disc title states its tracks' rates, and seeking in one can read it many times over.
        if ($track->bitrate > 0 || $video->source->isDisc()) {
            return $track->bitrate > 0 ? $track->bitrate : null;
        }
        $intervals = array_map(
            static fn (int $stretch): string => sprintf('%.3f%%+%d', $duration * $stretch / self::STRETCHES, self::STRETCH_SECONDS),
            range(0, self::STRETCHES - 1),
        );
        $result = ProcessExecutor::exec([
            $this->ffprobePath, '-v', 'error', '-select_streams', 'a:' . $ordinal, '-read_intervals', implode(',', $intervals),
            '-show_entries', 'packet=duration_time,size', '-of', 'csv=p=0',
            ...FFmpegArguments::videoSourceClause($video->source),
        ], self::TIMEOUT_SECONDS, $continue);
        preg_match_all('/^(\d+\.\d+),(\d+)/m', $result['output'], $packets);
        $seconds = array_sum($packets[1]);

        return $result['code'] !== 0 || $seconds <= 0.0 ? null : (int) round(array_sum($packets[2]) * 8 / $seconds);
    }
}
