<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\PresentationSelection;
use InvalidArgumentException;

/**
 * Builds a fragmented MP4 presentation that copies the source's video with its timing intact, and
 * its audio unless the source's needs converting.
 */
final class CopySegmentArguments
{
    /**
     * A stream copy is bound by disk, not by an encoder, so left alone it publishes a
     * whole movie before the session subscriber's lead throttle looks again. The input
     * is read in one burst of this many source seconds, then at the read rate below,
     * so the lead over the playhead starts under the throttle's 72-second pause mark
     * and keeps regrowing after it resumes at 36 seconds.
     */
    public const int INITIAL_BURST_SECONDS = 48;
    public const float READ_RATE = 2.0;

    /**
     * A stream copy keeps the source's codec tag, and the MP4 muxer refuses AVI's `H264` FourCC, so the
     * sample entry is named outright; HEVC takes `hvc1`, the entry browsers declare they play; VVC takes `vvc1`.
     */
    private const array VIDEO_TAGS = ['h264' => 'avc1', 'hevc' => 'hvc1', 'vvc' => 'vvc1'];

    /**
     * The MP4 sample entry of each audio codec a copy carries: the copy keeps an AVI or MPEG-TS stream's
     * own codec tag, which the DASH muxer's MP4 output refuses. FFmpeg writes DTS as `mp4a` with its
     * object type.
     */
    private const array AUDIO_TAGS = ['aac' => 'mp4a', 'ac3' => 'ac-3', 'eac3' => 'ec-3', 'dts' => 'mp4a', 'truehd' => 'mlpa'];

    public function __construct(private readonly string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    /**
     * @param float $sourceBoundary the keyframe the copy starts on, on the source's clock
     * @param string $videoCodec the selected video stream's codec, one of CopySourceTiming::VIDEO_CODECS
     * @param CopyAudioConversion|null $audioConversion the AAC encode of the selected audio, or null to copy it
     * @param int|null $sourceOffset the byte offset of the Blu-ray entry point whose keyframe is the boundary;
     *                               the copy reads from there instead of seeking to the boundary
     * @param string|null $audioCodec the selected audio stream's codec, which a copy that does not convert it
     *                                carries: AAC, or for a passthrough destination AC-3, E-AC-3, DTS or TrueHD
     * @return list<string>
     */
    public function build(
        VideoSourceInput $source,
        PresentationSelection $selection,
        string $outputDirectory,
        float $sourceBoundary = 0.0,
        string $videoCodec = 'h264',
        ?CopyAudioConversion $audioConversion = null,
        ?int $sourceOffset = null,
        ?string $audioCodec = null,
    ): array {
        if ($selection->mode !== 'copy' || $selection->outputContainer !== 'mp4' || $selection->videoStreamIndex === null
            || !is_finite($sourceBoundary) || $sourceBoundary < 0) {
            throw new InvalidArgumentException('A video copy requires selected streams, MP4 and a valid source boundary.');
        }
        if ($source->isDvdTitle()) {
            throw new InvalidArgumentException('A DVD title is always encoded, never copied.');
        }
        if ($sourceOffset !== null && ($sourceOffset < 0 || !$source->entersByOffset())) {
            throw new InvalidArgumentException('Only a Blu-ray title with entry points is read from a byte offset.');
        }
        $videoTag = self::VIDEO_TAGS[$videoCodec] ?? throw new InvalidArgumentException('A video copy passes only H.264, HEVC and VVC.');
        $conversion = $selection->audioStreamIndex === null ? null : $audioConversion;
        $audioTag = null;
        if ($selection->audioStreamIndex !== null && $conversion === null) {
            $audioTag = self::AUDIO_TAGS[$audioCodec ?? 'aac'] ?? throw new InvalidArgumentException('A copy passes only AAC, AC-3, E-AC-3, DTS and TrueHD audio.');
        }
        $arguments = [$this->ffmpegPath, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-threads', '1', '-copyts'];
        if ($sourceOffset !== null) {
            // A time seek on FFmpeg's bluray protocol searches the whole title; the offset is one byte seek
            // that libbluray lands on the entry point's keyframe.
            array_push($arguments, '-skip_initial_bytes', (string) $sourceOffset);
        } elseif ($sourceBoundary > 0) {
            array_push($arguments, '-seek_timestamp', '1', '-ss', sprintf('%.6f', $sourceBoundary));
            // Under -copyts and -seek_timestamp an accurate seek trims decoded audio from the seek time
            // plus the input's start time, which drops all audio of a Blu-ray title, whose clock starts
            // past zero; the converted audio is trimmed at the boundary by atrim instead.
            if ($conversion !== null) {
                $arguments[] = '-noaccurate_seek';
            }
        }
        // Under -copyts FFmpeg counts the burst from the seek boundary, and an input
        // offset would push the burst out by that boundary, so the boundary is
        // normalised on the output side instead.
        array_push(
            $arguments,
            '-readrate_initial_burst',
            (string) self::INITIAL_BURST_SECONDS,
            '-readrate',
            sprintf('%.1f', self::READ_RATE),
        );
        array_push($arguments, ...FFmpegArguments::videoSourceClause($source));
        array_push($arguments, '-map', '0:' . $selection->videoStreamIndex);
        if ($selection->audioStreamIndex !== null) {
            array_push($arguments, '-map', '0:' . $selection->audioStreamIndex);
        }
        if ($conversion !== null) {
            $profile = $conversion->profile;
            array_push(
                $arguments,
                '-c:v', 'copy', '-tag:v', $videoTag,
                '-c:a', $conversion->implementation->encoderName(),
                '-b:a', (string) $profile->bitrate,
                '-ac', (string) $profile->channelCount,
                '-ar', (string) $profile->sampleRate,
                '-af', implode(',', array_filter(
                    [
                        sprintf('atrim=start=%.6f', $sourceBoundary),
                        $conversion->filters,
                        // Audio that starts after the boundary would reach MP4 as an empty edit, which
                        // Chromium's Media Source ignores; silence from the boundary takes its place.
                        sprintf('aresample=%d:first_pts=%d', $profile->sampleRate, (int) round($sourceBoundary * $profile->sampleRate)),
                    ],
                    static fn(string $filter): bool => $filter !== '',
                )),
            );
        } else {
            array_push($arguments, '-c', 'copy', '-tag:v', $videoTag);
            if ($audioTag !== null) {
                array_push($arguments, '-tag:a', $audioTag);
            }
            // The MP4 muxer marks TrueHD experimental and refuses it without this.
            if ($audioTag === 'mlpa') {
                array_push($arguments, '-strict', 'experimental');
            }
        }
        // Signed composition offsets keep a reordered stream's first keyframe at its decode time, where
        // Media Source presents it. FFmpeg's MP4 demuxer reports such fragments' video later by the
        // reorder delay; Chromium and Firefox do not.
        array_push(
            $arguments,
            '-sn',
            '-dn',
            '-f',
            'dash',
            '-seg_duration',
            '6',
            '-dash_segment_type',
            'mp4',
            '-format_options',
            'movflags=+negative_cts_offsets',
            '-use_template',
            '1',
            '-use_timeline',
            '1',
            '-hls_playlist',
            '1',
            '-hls_master_name',
            'master.m3u8',
            '-adaptation_sets',
            $selection->audioStreamIndex === null ? 'id=0,streams=v' : 'id=0,streams=v id=1,streams=a',
            '-init_seg_name',
            'init-$RepresentationID$.mp4',
            '-media_seg_name',
            'track-$RepresentationID$-seg-$Number%05d$.m4s',
            '-output_ts_offset',
            sprintf('%.6f', -$sourceBoundary),
            rtrim($outputDirectory, '/') . '/manifest.mpd'
        );
        return $arguments;
    }
}
