<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

/**
 * The probes name every entry they read, so no tag a file carries is printed unless a parser
 * reads it: one large tag would otherwise fill the probe's bounded output.
 */
final class FFprobeArguments
{
    /** The entries AudioProbeResult reads. Its chapters are not among them: Bånder's own readers have those, and a file can hold thousands. */
    private const string AUDIO_ENTRIES = 'format=format_name,duration,start_time'
        . ':stream=index,codec_type,codec_name,channels,sample_rate,bit_rate,duration'
        . ':stream_disposition=default';

    /**
     * The entries VideoProbeResult and CopySourceTiming read. The Matroska `DURATION` stream tag
     * gives a film's end, `language` and `title` name its tracks, a chapter keeps its title, and the
     * Dolby Vision configuration record names its profile.
     */
    private const string VIDEO_ENTRIES = 'format=format_name,duration,start_time'
        . ':stream=index,codec_type,codec_name,width,height,sample_aspect_ratio,avg_frame_rate,r_frame_rate,pix_fmt,color_primaries,'
        . 'color_transfer,color_space,color_range,field_order,bit_rate,has_b_frames,time_base,start_pts,start_time,'
        . 'duration_ts,duration,channels,sample_rate,channel_layout'
        . ':stream_disposition=default,attached_pic,forced'
        . ':stream_tags=DURATION,language,title'
        . ':stream_side_data=dv_profile,rotation'
        . ':chapter=start_time,end_time:chapter_tags=title'
        . ':packet=stream_index,pts_time,flags';

    /** @return list<string> */
    public static function audio(string $sourcePath, string $ffprobePath = '/usr/bin/ffprobe'): array
    {
        return [$ffprobePath, '-threads', '2', '-v', 'error', '-print_format', 'json',
            '-show_entries', self::AUDIO_ENTRIES, ...FFmpegArguments::inputClause($sourcePath, FFmpegInputKind::LibraryAudio)];
    }

    /**
     * Counts the packets of one stream, which reads the whole file. Listing them would pass the bounded output.
     *
     * @return list<string>
     */
    public static function audioPacketCount(string $sourcePath, int $streamIndex, string $ffprobePath = '/usr/bin/ffprobe'): array
    {
        return [$ffprobePath, '-threads', '2', '-v', 'error', '-print_format', 'json', '-count_packets',
            '-select_streams', (string) $streamIndex, '-show_entries', 'stream=nb_read_packets',
            ...FFmpegArguments::inputClause($sourcePath, FFmpegInputKind::LibraryAudio)];
    }

    /** @return list<string> */
    public static function video(VideoSourceInput $source, string $ffprobePath = '/usr/bin/ffprobe'): array
    {
        return self::videoProbe(FFmpegArguments::videoSourceClause($source), $ffprobePath);
    }

    /** @return list<string> */
    public static function videoPackets(
        VideoSourceInput $source,
        int $streamIndex,
        float $start,
        float $end,
        string $ffprobePath = '/usr/bin/ffprobe',
    ): array {
        if ($streamIndex < 0 || !is_finite($start) || !is_finite($end) || $start < 0.0 || $end <= $start) {
            throw new \InvalidArgumentException('Invalid video packet interval.');
        }

        return [$ffprobePath, '-threads', '1', '-v', 'error', '-print_format', 'json',
            '-select_streams', (string) $streamIndex, '-show_entries', 'packet=pts_time',
            '-read_intervals', sprintf('%.6f%%%.6f', $start, $end),
            ...FFmpegArguments::videoSourceClause($source)];
    }

    /**
     * The probe of a worker's own `manifest.mpd`, which reads the same entries as a
     * library video probe through the DASH demuxer.
     *
     * @return list<string>
     */
    public static function publishedPresentation(string $manifestPath, string $ffprobePath = '/usr/bin/ffprobe'): array
    {
        return self::videoProbe(FFmpegArguments::inputClause($manifestPath, FFmpegInputKind::PublishedPresentation), $ffprobePath);
    }

    /**
     * @param list<string> $input the clause that opens the probed input
     * @return list<string>
     */
    private static function videoProbe(array $input, string $ffprobePath): array
    {
        return [$ffprobePath, '-threads', '2', '-v', 'error', '-print_format', 'json',
            '-show_entries', self::VIDEO_ENTRIES, '-read_intervals', '%+#128', ...$input];
    }
}
