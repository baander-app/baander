<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadAudio;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\SourceInputClauses;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;

/**
 * Builds the FFmpeg command that writes one audio track of a download, over the whole title, to an
 * MP4 file the join copies from: encoded once, because AAC joined across chunks leaves gaps at the
 * seams.
 *
 * A track the device plays in a codec MP4 carries is copied, cut at the video's end. Any other track
 * is converted to AAC-LC: mono and stereo stay, and more channels become 5.1, mixed down from 7.1,
 * and the track is padded with silence or cut so that it starts and ends with the video. A converted track gets
 * no loudness normalization or dynamic range compression.
 */
final readonly class DownloadAudioCommand
{
    public function __construct(
        private string $ffmpegPath = '/usr/bin/ffmpeg',
        private AacImplementation $aacImplementation = AacImplementation::Bac,
    ) {
    }

    /** Whether a track the device plays is copied: MP4 carries its codec. */
    public static function copies(AudioStreamInfo $track, bool $plays): bool
    {
        return $plays && in_array($track->codec, DownloadAudio::MP4_CODECS, true);
    }

    /**
     * @param int $ordinal the track's ordinal among the source's audio streams
     * @param bool $plays whether the device plays the track as it is
     * @param float $start where the video starts, in seconds from the source's start
     * @param float $duration the video's duration in seconds
     * @param string $output the track's file, written in a directory the command may write into
     * @return non-empty-list<string>
     */
    public function build(
        VideoSourceInput $source,
        AudioStreamInfo $track,
        int $ordinal,
        bool $plays,
        float $start,
        float $duration,
        string $output,
        ?float $sourceTimestampOrigin = null,
        int $audioOffsetMs = 0,
        ?float $sourceStartTime = null,
    ): array {
        if ($ordinal < 0 || !is_finite($duration) || $duration <= 0.0) {
            throw new InvalidArgumentException('An audio track needs its ordinal and the video\'s duration.');
        }
        $inputs = SourceInputClauses::open(
            $source,
            $start,
            sourceTimestampOrigin: $sourceTimestampOrigin,
            audioOffsetMs: $audioOffsetMs,
            sourceStartTime: $sourceStartTime,
        );
        $copy = self::copies($track, $plays) && ($inputs->audioFilters === '' || $inputs->audioCut !== null);
        $cut = $inputs->audioCut === null ? [] : ['-ss', sprintf('%.6f', $inputs->audioCut)];
        $end = sprintf('%.6f', $duration);
        $command = [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y',
            ...($inputs->copiesTimestamps ? ['-copyts'] : []),
            ...$inputs->audioSeek,
            ...$inputs->audioInput,
            '-map', sprintf('0:a:%d', $ordinal),
            ...($copy ? ['-c:a', 'copy', ...$cut, '-t', $end] : [
                '-c:a', $this->aacImplementation->encoderName(),
                ...($track->channels > 2 ? ['-ac', '6'] : []),
                '-b:a', (string) DownloadAudio::aacBitrate($track->channels),
                '-af', SourceInputClauses::chain([
                    $inputs->audioFilters,
                    sprintf('aresample=first_pts=0,apad=packet_size=1024:whole_dur=%1$s,atrim=end=%1$s', $end),
                ]),
            ]),
            '-map_metadata', '-1', '-map_chapters', '-1',
            '-f', 'mp4', $output,
        ];

        return DiscInputConfinement::command($command, $source, [dirname($output)]);
    }
}
