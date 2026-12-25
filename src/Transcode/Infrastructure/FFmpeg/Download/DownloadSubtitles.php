<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Service\TextFileDecoder;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ListedSubtitleExtraction;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetPreparation;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes a download's subtitles into its work directory: the text tracks the file carries as WebVTT
 * on the file's timeline, and the subtitle drawn into the picture as an ASS script with the source's
 * fonts, or as a copy of its image stream.
 *
 * The embedded streams of a Matroska source come from the blocks its index lists. Otherwise one pass over
 * the source extracts them all, because subtitle packets lie all along the file. The streams keep the source's timestamps: FFmpeg would otherwise move a stream whose first cue
 * lies before the source's start time, and count an MPEG stream's from its first cue. The
 * extraction runs in the download's own media child, not through the prepared assets playback uses, which
 * wait on the message queue. The codecs, the timestamp origin and the limits are theirs. A file takes its
 * name when it is complete, so a stopped extraction starts again and a resume extracts only what is missing.
 *
 * @phpstan-import-type ColourTags from DownloadBurnIn
 */
final readonly class DownloadSubtitles
{
    private const int MAX_FONT_BYTES = 64 * 1024 * 1024;

    private const int TIMEOUT_SECONDS = 4 * 3600;

    private const int FONT_TIMEOUT_SECONDS = 600;

    private const int PROBE_TIMEOUT_SECONDS = 60;

    private const array IMAGE_CODECS = ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle'];

    /** The first bytes of the font formats FreeType reads. */
    private const array FONT_SIGNATURES = ["\0\1\0\0", 'OTTO', 'ttcf', 'true', 'wOFF', 'wOF2'];

    public function __construct(
        private VideoSubtitleInventoryPort $inventory,
        private LibraryMediaFilesInterface $files,
        private string $ffmpegPath = '/usr/bin/ffmpeg',
        private string $ffprobePath = '/usr/bin/ffprobe',
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * @param PublicId $id the source video
     * @param float $start where the file's video starts, in seconds from the source's start
     * @param float $duration the file's duration in seconds
     * @param callable(): bool $continue asked while each command runs; false stops it, and the extraction fails
     *
     * @throws OfflineEncodeFailedException as source_changed when a key no longer names a subtitle of its kind
     * @throws RuntimeException when a subtitle cannot be extracted
     */
    public function extract(OfflineEncodeRequest $request, DownloadVideo $video, PublicId $id, float $start, float $duration, callable $continue): DownloadSubtitleFiles
    {
        if ($request->subtitles === [] && $request->burnInSubtitle === null) {
            return new DownloadSubtitleFiles();
        }
        $rows = array_column($this->inventory->tracks($id, LibraryReadScope::unrestricted()) ?? [], null, 'key');
        $tracks = [];
        $wanted = [];
        foreach ($request->subtitles as $position => $key) {
            $asset = $this->asset($id, $key);
            if ($asset === null || !($rows[$key]['isText'] ?? false)) {
                throw self::changed($key);
            }
            $path = self::path($request->workDirectory, $asset, 'vtt');
            $wanted[$path] = [$asset, 'vtt'];
            ['language' => $language, 'title' => $title, 'isForced' => $forced, 'isSdh' => $sdh] = $rows[$key];
            $tracks[] = new MuxTrack($path, TrackLanguage::code($language), TrackLanguage::title($title, $language), $position === 0, $forced, $sdh);
        }
        $drawn = $request->burnInSubtitle === null ? null : $this->asset($id, $request->burnInSubtitle) ?? throw self::changed($request->burnInSubtitle);
        $drawnPath = '';
        if ($drawn !== null) {
            $format = self::isImage($drawn) ? 'copy' : 'ass';
            $drawnPath = self::path($request->workDirectory, $drawn, $format);
            $wanted[$drawnPath] = [$drawn, $format];
        }
        $sourceClock = $video->probe->sourceTimestampOrigin ?? $video->probe->containerStartTime ?? 0.0;
        // Players count the cues of a file beside the video from the source's start.
        $clock = static fn (VideoSubtitleAsset $asset): float => $asset->sourceKind === 'sidecar' ? 0.0 : $sourceClock;
        $missing = array_filter($wanted, static fn (string $path): bool => !is_file($path), ARRAY_FILTER_USE_KEY);
        $this->readSource($video, $missing, $continue);
        foreach ($missing as $path => [$asset, $format]) {
            if ($asset->sourceKind === 'sidecar') {
                $this->readSidecar($asset, $format, $path . '.part', $continue);
            }
            $this->finish($path, $format, $video, $clock($asset) + $start, $duration);
        }

        return new DownloadSubtitleFiles($tracks, match (true) {
            $drawn === null => null,
            self::isImage($drawn) => $this->imageBurnIn($drawn, $drawnPath, $clock($drawn), $video, $continue),
            default => new DownloadBurnIn(self::identity($drawn), $drawnPath, $clock($drawn), $this->fonts($id, $drawn, $video, $request->workDirectory . '/fonts', $continue)),
        });
    }

    /** Null when the key names no subtitle of the source any more; a disc title carries only image streams. */
    private function asset(PublicId $id, string $key): ?VideoSubtitleAsset
    {
        $asset = $this->inventory->resolve($id, LibraryReadScope::unrestricted(), $key);

        return $asset === null || $asset->sourceKind === 'font' || ($asset->source->discTitle !== null && !self::isImage($asset)) ? null : $asset;
    }

    /**
     * Writes the missing embedded streams under temporary names.
     *
     * @param array<string, array{VideoSubtitleAsset, string}> $missing the subtitles to write with their formats, by path
     * @param callable(): bool $continue
     */
    private function readSource(DownloadVideo $video, array $missing, callable $continue): void
    {
        $streams = [];
        foreach ($missing as $path => [$asset, $format]) {
            if ($asset->sourceKind !== 'sidecar') {
                $streams[] = ['streamIndex' => (int) $asset->streamIndex, 'format' => $format, 'path' => $path . '.part'];
            }
        }
        if ($streams === []) {
            return;
        }
        $listed = !$video->source->isDisc() && ListedSubtitleExtraction::extract(
            $video->source->path,
            $streams,
            0.0,
            $this->ffmpegPath,
            self::TIMEOUT_SECONDS,
            $continue(...),
        );
        if ($listed) {
            return;
        }
        $command = FFmpegArguments::subtitleAssetsExtraction($video->source, $streams, 0.0, $this->ffmpegPath);
        try {
            $this->run(DiscInputConfinement::command($command, $video->source, [dirname($streams[0]['path'])]), $continue);
        } catch (RuntimeException $failure) {
            $this->filesystem->remove(array_column($streams, 'path'));
            throw $failure;
        }
    }

    /**
     * The fonts attached to the source, each under its stream's number, for libass to load; files that
     * are no font are left out. Attachments lie in the source's header, so this reads no media.
     *
     * @param callable(): bool $continue
     */
    private function fonts(PublicId $id, VideoSubtitleAsset $script, DownloadVideo $video, string $directory, callable $continue): ?string
    {
        if ($script->fontKeys === [] || is_dir($directory)) {
            return $script->fontKeys === [] ? null : $directory;
        }
        $partial = $directory . '.part';
        $this->filesystem->remove($partial);
        $this->filesystem->mkdir($partial, 0750);
        $fonts = array_map(function (string $key) use ($id, $partial): array {
            $font = $this->inventory->resolve($id, LibraryReadScope::unrestricted(), $key) ?? throw self::changed($key);

            return ['streamIndex' => (int) $font->streamIndex, 'format' => 'font', 'path' => sprintf('%s/%d', $partial, (int) $font->streamIndex)];
        }, $script->fontKeys);
        $paths = array_column($fonts, 'path');
        $withinLimit = static fn (): bool => array_sum(array_map(self::bytes(...), $paths)) <= self::MAX_FONT_BYTES;
        try {
            $this->run(FFmpegArguments::subtitleAssetsExtraction($video->source, $fonts, ffmpegPath: $this->ffmpegPath), static fn (): bool => $withinLimit() && $continue(), self::FONT_TIMEOUT_SECONDS);
            if (!$withinLimit()) {
                throw new RuntimeException(sprintf('The fonts attached to the source hold more than %d bytes.', self::MAX_FONT_BYTES));
            }
        } catch (RuntimeException $failure) {
            $this->filesystem->remove($partial);
            throw $failure;
        }
        $this->filesystem->remove(array_filter($paths, static fn (string $path): bool => !in_array((string) @file_get_contents($path, length: 4), self::FONT_SIGNATURES, true)));
        $this->filesystem->rename($partial, $directory);

        return $directory;
    }

    /**
     * A file beside the video as the library resolves it, converted unless it already is WebVTT.
     *
     * @param callable(): bool $continue
     */
    private function readSidecar(VideoSubtitleAsset $asset, string $format, string $path, callable $continue): void
    {
        $contents = $asset->libraryId === null || $asset->resolvedPath === null ? null : $this->files->readSidecar($asset->libraryId, $asset->resolvedPath, SubtitleAssetPreparation::MAX_BYTES);
        if ($contents === null) {
            throw new RuntimeException(sprintf('The subtitle %s beside the video cannot be read within its limit.', $asset->key));
        }
        if ($asset->sidecarContentDigest !== null && !hash_equals($asset->sidecarContentDigest, hash('xxh3', $contents))) {
            throw self::changed($asset->key);
        }
        $contents = TextFileDecoder::utf8($contents, $asset->language);
        if ($format === 'vtt' && $asset->codec === 'webvtt') {
            $this->filesystem->dumpFile($path, $contents);

            return;
        }
        $input = $path . '.input';
        try {
            $this->filesystem->dumpFile($input, $contents);
            $this->run(FFmpegArguments::subtitleAssetExtraction($input, null, $path, $format, $asset->codec, true, ffmpegPath: $this->ffmpegPath), $continue);
        } finally {
            @unlink($input);
        }
    }

    /**
     * Checks an extracted file and gives it its name: a text track on the download's timeline, a script in
     * the picture's colours.
     *
     * @param float $start where the video starts on the extracted file's clock
     */
    private function finish(string $path, string $format, DownloadVideo $video, float $start, float $duration): void
    {
        $partial = $path . '.part';
        if ($format === 'copy') {
            $this->filesystem->rename($partial, $path, true);

            return;
        }
        $bytes = self::bytes($partial);
        $contents = $bytes > 0 && $bytes < SubtitleAssetPreparation::MAX_BYTES ? (string) file_get_contents($partial) : '';
        $valid = $format === 'vtt' ? preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:\s|$)/', $contents) === 1 : str_contains(substr($contents, 0, 4096), '[Script Info]');
        if (!$valid) {
            @unlink($partial);
            throw new RuntimeException(sprintf('A subtitle holds no text or more than %d bytes.', SubtitleAssetPreparation::MAX_BYTES));
        }
        $this->filesystem->dumpFile($path, match (true) {
            $format === 'vtt' => DownloadCues::cut($contents, $start, $duration),
            $video->hdr => HdrSubtitleColours::script($contents, $video->hlg()),
            default => $contents,
        });
        @unlink($partial);
    }

    /** @param callable(): bool $continue */
    private function imageBurnIn(VideoSubtitleAsset $asset, string $path, float $clock, DownloadVideo $video, callable $continue): DownloadBurnIn
    {
        $output = $this->run([
            $this->ffprobePath, '-v', 'error', '-select_streams', 's:0', '-show_entries', 'stream=width,height', '-of', 'default=noprint_wrappers=1',
            ...FFmpegArguments::inputClause($path, FFmpegInputKind::DownloadSubtitleImages),
        ], $continue, self::PROBE_TIMEOUT_SECONDS);
        $stated = preg_match('/^width=([1-9]\d*)\R+height=([1-9]\d*)$/m', $output, $size) === 1;

        return new DownloadBurnIn(
            self::identity($asset),
            $path,
            $clock,
            canvas: $stated ? [(int) $size[1], (int) $size[2]] : $video->picture->turned($video->probe->width, $video->probe->height),
            coversFrame: $asset->codec === 'dvd_subtitle',
            picture: $this->pictureTags($video, $continue),
        );
    }

    /**
     * The colour tags of the picture the encoder gets: BT.709 after a tone map, the source's otherwise.
     * They are read from the source because the library probe states BT.709 for an untagged one.
     *
     * @param callable(): bool $continue
     * @return ColourTags
     */
    private function pictureTags(DownloadVideo $video, callable $continue): array
    {
        if ($video->hdrSource() && !$video->hdr) {
            return DownloadBurnIn::BT709;
        }
        if ($video->picture->profile5()) {
            return ['range' => 'tv', 'primaries' => 'bt2020', 'transfer' => 'smpte2084', 'matrix' => 'bt2020nc'];
        }
        $output = $this->run(DiscInputConfinement::command([
            $this->ffprobePath, '-v', 'error', '-select_streams', 'V:0', '-show_entries', 'stream=color_range,color_space,color_transfer,color_primaries', '-of', 'default=noprint_wrappers=1',
            ...FFmpegArguments::videoSourceClause($video->source),
        ], $video->source), $continue, self::PROBE_TIMEOUT_SECONDS);
        $tag = static fn (string $name): string => preg_match('/^color_' . $name . '=([a-z0-9-]+)$/m', $output, $value) === 1 && $value[1] !== 'reserved' ? $value[1] : 'unknown';

        return ['range' => $tag('range'), 'primaries' => $tag('primaries'), 'transfer' => $tag('transfer'), 'matrix' => $tag('space')];
    }

    /**
     * @param list<string> $command
     * @param callable(): bool $continue
     */
    private function run(array $command, callable $continue, int $timeoutSeconds = self::TIMEOUT_SECONDS): string
    {
        $result = ProcessExecutor::exec($command, $timeoutSeconds, $continue);

        return $result['code'] === 0 ? $result['output'] : throw new RuntimeException('The subtitles could not be extracted: ' . trim($result['error']));
    }

    private static function path(string $workDirectory, VideoSubtitleAsset $asset, string $format): string
    {
        return sprintf('%s/subtitle-%s.%s', $workDirectory, hash('xxh128', self::identity($asset)), $format === 'copy' ? 'mkv' : $format);
    }

    private static function identity(VideoSubtitleAsset $asset): string
    {
        return $asset->key . ' ' . $asset->revision;
    }

    private static function isImage(VideoSubtitleAsset $asset): bool
    {
        return in_array($asset->codec, self::IMAGE_CODECS, true);
    }

    private static function bytes(string $path): int
    {
        clearstatcache(true, $path);

        return (int) @filesize($path);
    }

    private static function changed(string $key): OfflineEncodeFailedException
    {
        return new OfflineEncodeFailedException(OfflineEncodeError::SourceChanged, sprintf('The source no longer has the subtitle %s.', $key));
    }
}
