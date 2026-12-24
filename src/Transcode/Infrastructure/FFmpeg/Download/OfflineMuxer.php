<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Joins a download's closed chunks by stream copy into one MP4 with its audio tracks, text subtitles
 * as `mov_text`, chapters, metadata tags and cover art, and verifies the file before it takes its
 * final name.
 *
 * Before the join every chunk must hold the frames it closed with and share the first chunk's global
 * header, which the joined file's sample entry carries for all of them. Each chunk takes its planned
 * length in the join, so frames the source lost move nothing after them. After it, the video must
 * hold the chunks' frames, every audio track must last as long as its own file within
 * MAX_AUDIO_GAP_SECONDS, the video and every track must end no later than that after the planned
 * length, and reading every packet must report no error. The join reads only the work directory. The primary
 * audio track comes first and plays by default; HEVC is tagged `hvc1` and VVC `vvc1`; the index
 * precedes the media.
 */
final readonly class OfflineMuxer
{
    /** The metadata tags a download carries. */
    public const array TAGS = ['title', 'date', 'show', 'season_number', 'episode_sort', 'episode_id'];

    /** How much shorter than its file an audio track may come out, and how much later than planned the video or a track may end. */
    private const float MAX_AUDIO_GAP_SECONDS = 1.0;

    private const int TIMEOUT_SECONDS = 3600;

    public function __construct(
        private string $ffmpegPath = '/usr/bin/ffmpeg',
        private string $ffprobePath = '/usr/bin/ffprobe',
    ) {
    }

    /**
     * The frame count an MP4 chunk's index states and the hash of its global header.
     *
     * @param null|callable(): bool $continue asked while ffprobe runs; false stops it, and the read fails
     * @return array{frames: int, extradata: string}
     */
    public function chunkHeader(string $path, ?callable $continue = null): array
    {
        $result = ProcessExecutor::exec([
            $this->ffprobePath, '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=nb_frames,extradata_hash', '-show_data_hash', 'SHA256',
            '-of', 'default=noprint_wrappers=1',
            ...FFmpegArguments::inputClause($path, FFmpegInputKind::DownloadChunk),
        ], 60, $continue);
        if ($result['code'] !== 0
            || preg_match('/^nb_frames=(\d+)$/m', $result['output'], $frames) !== 1
            || preg_match('/^extradata_hash=(\S+)$/m', $result['output'], $extradata) !== 1
        ) {
            throw new DownloadJoinFailure(DownloadJoinError::ChunkMissing, sprintf('%s could not be read: %s', basename($path), trim($result['error'])));
        }

        return ['frames' => (int) $frames[1], 'extradata' => $extradata[1]];
    }

    /**
     * The packets an audio track's MP4 file holds, from its index.
     *
     * @param null|callable(): bool $continue asked while ffprobe runs; false stops it, and the read fails
     */
    public function audioPackets(string $path, ?callable $continue = null): int
    {
        $result = ProcessExecutor::exec([
            $this->ffprobePath, '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=nb_frames',
            '-of', 'default=noprint_wrappers=1',
            ...FFmpegArguments::inputClause($path, FFmpegInputKind::DownloadChunk),
        ], 60, $continue);
        if ($result['code'] !== 0 || preg_match('/^nb_frames=(\d+)$/m', $result['output'], $packets) !== 1) {
            throw new DownloadJoinFailure(DownloadJoinError::ChunkMissing, sprintf('%s could not be read: %s', basename($path), trim($result['error'])));
        }

        return (int) $packets[1];
    }

    /**
     * @param string $codec the video codec: `h264`, `hevc`, `av1` or `vvc`
     * @param list<MuxTrack> $audio the audio tracks' MP4 files, the primary track first
     * @param list<MuxTrack> $subtitles the text subtitle tracks' WebVTT files on the video's timeline, at most one of them the default
     * @param list<array{start: float, end: float, title: string}> $chapters on the source's timeline
     * @param array<string, string> $tags by name from TAGS
     * @param ?string $cover the poster's JPEG, PNG or WebP file
     * @param null|callable(): bool $continue asked while each command runs; false stops it, and the join fails
     */
    public function join(
        ChunkManifest $manifest,
        string $codec,
        array $audio,
        array $subtitles,
        array $chapters,
        array $tags,
        ?string $cover,
        string $output,
        ?callable $continue = null,
    ): void {
        if (array_diff_key($tags, array_flip(self::TAGS)) !== []) {
            throw new InvalidArgumentException('A download carries only the tags ' . implode(', ', self::TAGS) . '.');
        }
        $this->verifyChunks($manifest, $continue);
        $directory = dirname($manifest->chunkPath(0));
        $list = $directory . '/chunks.ffconcat';
        $lines = array_map(static fn (Chunk $chunk): string => sprintf("file %s\nduration %.6f", basename($manifest->chunkPath($chunk->index)), $chunk->seconds()), $manifest->plan->chunks);
        $metadata = $directory . '/chapters.ffmeta';
        $filesystem = new Filesystem();
        $filesystem->dumpFile($list, "ffconcat version 1.0\n" . implode("\n", $lines) . "\n");
        $filesystem->dumpFile($metadata, self::chapterMetadata($chapters, $manifest->plan));
        $temporary = $output . '.part';
        $result = ProcessExecutor::exec($this->command($list, $metadata, $codec, $audio, $subtitles, $tags, $cover, $temporary), self::TIMEOUT_SECONDS, $continue);
        if ($result['code'] !== 0) {
            @unlink($temporary);
            throw new DownloadJoinFailure(DownloadJoinError::JoinFailed, trim($result['error']));
        }
        $this->verifyOutput($temporary, $manifest, $audio, $continue);
        if (!@rename($temporary, $output)) {
            throw new DownloadJoinFailure(DownloadJoinError::JoinFailed, 'the joined file could not take its name');
        }
    }

    private function verifyChunks(ChunkManifest $manifest, ?callable $continue): void
    {
        $first = null;
        foreach ($manifest->plan->chunks as $chunk) {
            $header = $this->chunkHeader($manifest->chunkPath($chunk->index), $continue);
            if ($header['frames'] !== $manifest->chunkFrames($chunk->index)) {
                throw DownloadJoinFailure::chunkFrames($chunk, $header['frames']);
            }
            $first ??= $header['extradata'];
            if ($header['extradata'] !== $first) {
                throw new DownloadJoinFailure(DownloadJoinError::ChunkHeader, sprintf('chunk %d\'s global header %s differs from chunk 0\'s %s', $chunk->index, $header['extradata'], $first));
            }
        }
    }

    /**
     * @param list<MuxTrack> $audio
     * @param list<MuxTrack> $subtitles
     * @param array<string, string> $tags
     * @return non-empty-list<string>
     */
    private function command(string $list, string $metadata, string $codec, array $audio, array $subtitles, array $tags, ?string $cover, string $output): array
    {
        $inputs = FFmpegArguments::inputClause($list, FFmpegInputKind::DownloadChunkList);
        $input = 0;
        $maps = ['-map', '0:v:0'];
        $options = ['-disposition:v:0', 'default'];
        foreach ($audio as $index => $track) {
            array_push($inputs, ...FFmpegArguments::inputClause($track->path, FFmpegInputKind::DownloadChunk));
            array_push($maps, '-map', sprintf('%d:a:0', ++$input));
            array_push($options, ...self::trackOptions('a', $index, $track, $index === 0 ? ['default'] : []));
        }
        foreach ($subtitles as $index => $track) {
            array_push($inputs, ...FFmpegArguments::inputClause($track->path, FFmpegInputKind::DownloadSubtitle));
            array_push($maps, '-map', sprintf('%d:s:0', ++$input));
            array_push($options, ...self::trackOptions('s', $index, $track, [
                ...($track->default ? ['default'] : []),
                ...($track->forced ? ['forced'] : []),
                ...($track->hearingImpaired ? ['hearing_impaired'] : []),
            ]));
        }
        array_push($inputs, ...FFmpegArguments::inputClause($metadata, FFmpegInputKind::DownloadMetadata));
        $metadataInput = ++$input;
        if ($cover !== null) {
            array_push($inputs, ...FFmpegArguments::inputClause($cover, FFmpegInputKind::DownloadCover));
            array_push($maps, '-map', sprintf('%d:v:0', ++$input));
            $extension = pathinfo($cover, PATHINFO_EXTENSION) |> strtolower(...);
            // MP4 carries JPEG and PNG cover art; a WebP poster is converted to JPEG.
            $convert = in_array($extension, ['jpg', 'jpeg', 'png'], true) ? [] : ['-c:v:1', 'mjpeg'];
            array_push($options, ...$convert, ...['-disposition:v:1', 'attached_pic']);
        }
        foreach ($tags as $name => $value) {
            array_push($options, '-metadata', $name . '=' . $value);
        }
        $entry = DownloadEncoder::sampleEntryTag($codec);

        return [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y',
            // Without it FFmpeg moves each input to zero, and a track that starts after the video plays early.
            '-copyts',
            ...$inputs,
            ...$maps,
            '-c', 'copy', '-c:s', 'mov_text',
            ...($entry === null ? [] : ['-tag:v:0', $entry]),
            ...$options,
            // Dropping only the global and stream metadata keeps the chapters' titles.
            '-map_metadata:g', '-1', '-map_metadata:s', '-1', '-map_chapters', (string) $metadataInput,
            '-movflags', '+faststart',
            '-f', 'mp4', $output,
        ];
    }

    /**
     * @param list<string> $dispositions
     * @return list<string>
     */
    private static function trackOptions(string $type, int $index, MuxTrack $track, array $dispositions): array
    {
        $stream = sprintf('%s:%d', $type, $index);

        return [
            '-disposition:' . $stream, $dispositions === [] ? '0' : implode('+', $dispositions),
            '-metadata:s:' . $stream, 'language=' . $track->language,
            ...($track->title === '' ? [] : ['-metadata:s:' . $stream, 'title=' . $track->title]),
        ];
    }

    /**
     * The chapters moved to the video's start and cut to its length, as an FFmpeg metadata file.
     *
     * @param list<array{start: float, end: float, title: string}> $chapters
     */
    private static function chapterMetadata(array $chapters, ChunkPlan $plan): string
    {
        $metadata = ";FFMETADATA1\n";
        foreach ($chapters as $chapter) {
            $start = max(0, (int) round(($chapter['start'] - $plan->start()) * 1000));
            $end = (int) round(($chapter['end'] - $plan->start()) * 1000);
            if ($end <= $start) {
                continue;
            }
            $title = preg_replace('/[=;#\\\\\n]/', '\\\\$0', $chapter['title']);
            $metadata .= sprintf("[CHAPTER]\nTIMEBASE=1/1000\nSTART=%d\nEND=%d\ntitle=%s\n", $start, $end, $title);
        }

        return $metadata;
    }

    /** When the audio track of an MP4 file ends, in seconds. */
    private function audioEnd(string $path, ?callable $continue): float
    {
        $result = ProcessExecutor::exec([
            $this->ffprobePath, '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=start_time,duration', '-of', 'json',
            ...FFmpegArguments::inputClause($path, FFmpegInputKind::DownloadChunk),
        ], 60, $continue);
        $stream = json_decode($result['output'], true)['streams'][0] ?? null;

        return $result['code'] === 0 && is_array($stream)
            ? self::end($stream)
            : throw new DownloadJoinFailure(DownloadJoinError::ChunkMissing, sprintf('%s could not be read: %s', basename($path), trim($result['error'])));
    }

    /** @param array<string, mixed> $stream the start and duration ffprobe reads from a track */
    private static function end(array $stream): float
    {
        return (float) ($stream['start_time'] ?? 0) + (float) ($stream['duration'] ?? 0);
    }

    /** @param list<MuxTrack> $tracks the audio tracks the file was joined from */
    private function verifyOutput(string $path, ChunkManifest $manifest, array $tracks, ?callable $continue): void
    {
        $frames = $manifest->closedFrames();
        $length = $manifest->plan->duration();
        $ends = array_map(fn (MuxTrack $track): float => $this->audioEnd($track->path, $continue), $tracks);
        $result = ProcessExecutor::exec([
            $this->ffprobePath, '-v', 'error', '-count_packets',
            '-show_entries', 'stream=codec_type,nb_read_packets,start_time,duration:stream_disposition=attached_pic', '-of', 'json',
            ...FFmpegArguments::inputClause($path, FFmpegInputKind::DownloadChunk),
        ], self::TIMEOUT_SECONDS, $continue);
        if ($result['code'] !== 0 || trim($result['error']) !== '') {
            @unlink($path);
            throw new DownloadJoinFailure(DownloadJoinError::OutputUnreadable, trim($result['error']));
        }
        try {
            $streams = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR)['streams'] ?? [];
        } catch (JsonException) {
            $streams = [];
        }
        $video = array_find($streams, static fn (array $stream): bool => $stream['codec_type'] === 'video' && ($stream['disposition']['attached_pic'] ?? 0) === 0);
        $audio = array_values(array_filter($streams, static fn (array $stream): bool => $stream['codec_type'] === 'audio'));
        $failure = match (true) {
            $video === null || (int) ($video['nb_read_packets'] ?? 0) !== $frames => new DownloadJoinFailure(
                DownloadJoinError::OutputFrames,
                sprintf('the video holds %d frames, its chunks %d', (int) ($video['nb_read_packets'] ?? 0), $frames),
            ),
            // The end can come early: a source may have lost its last frames.
            self::end($video) > $length + self::MAX_AUDIO_GAP_SECONDS || count($audio) !== count($tracks) || array_any(
                $audio,
                static fn (array $stream, int $index): bool => self::end($stream) < $ends[$index] - self::MAX_AUDIO_GAP_SECONDS
                    || self::end($stream) > $length + self::MAX_AUDIO_GAP_SECONDS,
            ) => new DownloadJoinFailure(
                DownloadJoinError::OutputDurations,
                sprintf('the video lasts %s s of %.3f planned, its audio %s, joined from %s', self::end($video), $length, implode(', ', array_map(self::end(...), $audio)), implode(', ', $ends)),
            ),
            default => null,
        };
        if ($failure !== null) {
            @unlink($path);
            throw $failure;
        }
    }
}
