<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\SourceInputClauses;
use App\Transcode\Infrastructure\FFmpeg\VideoFilterBuilder;
use InvalidArgumentException;

/**
 * Builds the FFmpeg command of one download chunk: a zero-based MP4 of the chunk's frames, sought to
 * the chunk's start before the input opens and bounded by the chunk's length, so that frames the
 * source lost are not made up from the next chunk, and by its packet count.
 *
 * Every chunk of a download shares one global header, so the concat demuxer can join them by
 * stream copy: the encoder pins its profile, level and tier, libx265 writes no option SEI and
 * closes its GOPs, VAAPI encoders open every GOP with an IDR frame, and no encoder writes Dolby
 * Vision metadata. Interlaced video is deinterlaced frame for frame with bwdif, the frame rate is
 * kept, and the picture is scaled with lanczos in software, then uploaded for a VAAPI encoder.
 * The frames of a variable-rate source keep their own times: FFmpeg would otherwise round them to the
 * frame rate it guesses, and drop those that fall together.
 * An HDR source whose HDR is not kept is tone-mapped to BT.709 after scaling and loses its HDR
 * metadata. When libplacebo filters the picture, one libplacebo pass scales it with lanczos,
 * reshapes a profile 5 picture and tone-maps it. A burned-in subtitle is drawn last, in software.
 */
final readonly class DownloadCommandBuilder
{
    /** Keeps one frame per interlaced frame. */
    public const string DEINTERLACE = 'bwdif=mode=send_frame';

    /**
     * How far, in percent, SVT-AV1's VBR may leave its target rate. Its own tolerance accepts half the
     * rate, and a passage whose quantizer it does not lower then stays 20% to 30% short of it.
     */
    private const string SVT_AV1_TOLERANCE = 'undershoot-pct=0:overshoot-pct=5';

    /**
     * Every chunk opens with an IDR frame and closes its GOPs, and carries no HRD, so that chunks join.
     * With more threads than the picture has rows of blocks libvvenc encodes frames in parallel (IFP),
     * and with an intra period below its 32-frame GOP its rate control then spends a tenth of the rate.
     */
    public const string VVENC_PARAMETERS = 'POC0IDR=1:DecodingRefreshType=idr_no_radl:IntraPeriod=30:HrdParametersPresent=0:IFP=0';

    /** How long before the chunk's end its bound lies, in seconds: more than a time in Matroska's milliseconds is rounded by. */
    private const float BOUND_MARGIN = 0.002;

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    /**
     * @param string $output the chunk's file, written in a directory the command may write into
     * @param int $threads the threads of the decoder, of the filter graph and of a software encoder
     * @return non-empty-list<string>
     */
    public function chunk(DownloadVideo $video, Chunk $chunk, ChunkRate $rate, string $output, int $threads): array
    {
        $inputs = $video->openAt($chunk->startSeconds());
        $command = [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y',
            '-filter_threads', (string) $threads,
            ...self::device($video),
            '-threads', (string) $threads,
            ...$inputs->videoInput,
            ...$this->picture($video, $chunk, $inputs->videoFilters, $threads),
            '-frames:v', (string) $chunk->packets(),
            ...$this->encoderOptions($video, $threads),
            ...self::rateOptions($video, $rate),
            '-map_metadata', '-1', '-map_chapters', '-1',
            '-f', 'mp4', $output,
        ];

        return DiscInputConfinement::command($command, $video->source, [dirname($output)]);
    }

    /**
     * The decode of the chunk's source frames that keeps those carrying Dolby Vision metadata, and
     * writes their count to its standard output as its last `frame=` line.
     *
     * @return non-empty-list<string>
     */
    public function dolbyVisionFrames(DownloadVideo $video, Chunk $chunk, int $threads): array
    {
        $inputs = $video->openAt($chunk->startSeconds());
        $filters = [$inputs->videoFilters, sprintf('trim=end_frame=%d', $chunk->frames), 'sidedata=mode=select:type=DOVI_METADATA'];
        $command = [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error',
            '-threads', (string) $threads,
            ...$inputs->videoInput,
            '-map', '0:V:0',
            '-vf', SourceInputClauses::chain($filters),
            '-f', 'null', '-progress', 'pipe:1', '-stats_period', '3600', '-',
        ];

        return DiscInputConfinement::command($command, $video->source);
    }

    /**
     * A digest of everything that shapes a chunk's global header and picture: the encoder, its pinned
     * options and the picture filters. Chunks that share it join.
     */
    public function parameterHash(DownloadVideo $video): string
    {
        $parameters = [
            $video->encoder->encoder, $video->encoder->device, $this->encoderOptions($video), $this->pictureFilters($video),
            ...($video->libplacebo === null ? [] : [$video->libplacebo->path()]),
            ...($video->burnIn === null ? [] : [$video->burnIn->identity]),
        ];

        return hash('xxh128', json_encode($parameters, JSON_THROW_ON_ERROR));
    }

    /**
     * The filters that end the chunk where the next one starts and start it at zero. When the source
     * lost the chunk's first frames, the next one shows from zero and the others keep their time. A
     * DVD title is entered on a clock of its own, which only its first frame ties to the plan's.
     *
     * @return list<string>
     */
    private static function timing(DownloadVideo $video, Chunk $chunk): array
    {
        $bound = sprintf('trim=end=%.6f', $chunk->seconds() - self::BOUND_MARGIN);

        return $video->source->isDvdTitle() ? ['setpts=PTS-STARTPTS', $bound] : [$bound, 'setpts=if(N\\,PTS\\,0)'];
    }

    /**
     * The options that map the chunk's picture through its filters: a subtitle is drawn once the
     * picture is on the chunk's own timeline, an image stream from an input of its own.
     *
     * @return list<string>
     */
    private function picture(DownloadVideo $video, Chunk $chunk, string $lead, int $threads): array
    {
        $burnIn = $video->burnIn;
        $picture = [$lead, ...$this->pictureFilters($video, $burnIn === null), ...self::timing($video, $chunk)];
        if ($burnIn === null) {
            return ['-map', '0:V:0', '-vf', SourceInputClauses::chain($picture)];
        }
        $upload = $video->encoder->accelerator !== HardwareAccelerator::Vaapi ? [] : [
            $video->bitDepth === 10 ? 'format=p010le' : 'format=nv12',
            $video->libplacebo === null ? 'hwupload' : LibplaceboChain::VAAPI_UPLOAD,
        ];
        $start = $chunk->startSeconds();
        if ($burnIn->canvas === null) {
            return ['-map', '0:V:0', '-vf', SourceInputClauses::chain([...$picture, BurnInFilters::script($burnIn, $video, $start), ...$upload])];
        }

        return [
            ...BurnInFilters::imageInput($burnIn, $burnIn->canvas, $start),
            '-filter_complex_threads', (string) $threads,
            '-filter_complex', BurnInFilters::imageGraph($burnIn, $burnIn->canvas, $video, $picture, $upload),
            '-map', '[burned]',
        ];
    }

    /**
     * @param bool $uploads whether a VAAPI encoder's picture leaves the filters uploaded; otherwise it
     *                      leaves them in the planar format of its depth, which subtitles are drawn on
     * @return list<string>
     */
    private function pictureFilters(DownloadVideo $video, bool $uploads = true): array
    {
        $probe = $video->probe;
        $vaapi = $uploads && $video->encoder->accelerator === HardwareAccelerator::Vaapi;
        $filters = [...self::hdrColours($video), ...($probe->isInterlaced ? [self::DEINTERLACE] : [])];
        if ($video->libplacebo !== null) {
            return [...$filters, ...self::libplaceboFilters($video, $vaapi)];
        }
        if ($video->scales()) {
            [$width, $height] = $video->frame();
            $filters[] = sprintf('scale=%d:%d:flags=lanczos', $width, $height);
            if ($video->tier !== null) {
                $filters[] = 'setsar=1';
            }
        }
        $toneMap = self::toneMap($video);
        if ($toneMap !== null && !$video->hdr) {
            $filters[] = $toneMap;
        }
        $tenBit = $video->bitDepth === 10;
        $filters[] = $vaapi
            ? ($tenBit ? 'format=p010le,hwupload' : 'format=nv12,hwupload')
            : ($tenBit ? 'format=yuv420p10le' : 'format=yuv420p');

        return $filters;
    }

    /**
     * libplacebo's pass, then the square pixels of a tier's frame and, for SDR, the loss of the HDR
     * metadata the source's stream states.
     *
     * @return list<string>
     */
    private static function libplaceboFilters(DownloadVideo $video, bool $vaapi): array
    {
        $tenBit = $video->bitDepth === 10;
        $format = $vaapi ? ($tenBit ? 'p010' : 'nv12') : ($tenBit ? 'yuv420p10le' : 'yuv420p');
        $scales = $video->scales();

        return [
            LibplaceboChain::filter($video->hdr, $format, $scales ? $video->frame() : null, $video->picture->profile5()),
            ...($scales && $video->tier !== null ? ['setsar=1'] : []),
            ...($video->hdr ? [] : [VideoFilterBuilder::HDR_METADATA_DELETION]),
            ...($vaapi ? [LibplaceboChain::VAAPI_UPLOAD] : []),
        ];
    }

    /**
     * The colours of an HDR source that no software tone map states. libplacebo takes a profile 5
     * picture's from its RPU.
     *
     * @return list<string>
     */
    public static function hdrColours(DownloadVideo $video): array
    {
        $colours = $video->probe->colorSpace;

        return $colours?->isHdr() !== true || $video->picture->profile5() || ($video->libplacebo === null && !$video->hdr)
            ? []
            : [VideoFilterBuilder::hdrColours($colours)];
    }

    /**
     * The software tone map that takes the download's HDR source to BT.709 when the encode does not
     * keep its HDR, the method chosen as for the source's tier; null for an SDR source.
     */
    public static function toneMap(DownloadVideo $video): ?string
    {
        $probe = $video->probe;
        if ($probe->colorSpace?->isHdr() !== true) {
            return null;
        }
        $tier = $video->tier ?? QualityTier::source($probe->width, $probe->height);

        // A BT.709 picture carries no HDR10 metadata. zscale drops it from each frame, but the filter
        // graph keeps the source's copy as global side data, which the encoder writes into the sample
        // entry and the bitstream unless the tone map deletes it.
        return VideoFilterBuilder::create()
            ->tonemap($probe, VideoProcessingRules::resolveToneMapMethod($probe, $tier), ColorSpace::bt709(), deletesHdrMetadata: true)
            ->build();
    }

    /** @return list<string> */
    private static function device(DownloadVideo $video): array
    {
        if ($video->libplacebo !== null) {
            return LibplaceboChain::device($video->libplacebo->vaapiDevice);
        }
        if ($video->encoder->accelerator !== HardwareAccelerator::Vaapi) {
            return [];
        }

        return ['-init_hw_device', 'vaapi=va:' . $video->encoder->device, '-filter_hw_device', 'va'];
    }

    /** @return list<string> */
    private function encoderOptions(DownloadVideo $video, ?int $threads = null): array
    {
        $encoder = $video->encoder;
        $level = $video->level();
        $hevcProfile = $video->bitDepth === 10 ? 'main10' : 'main';
        $entry = DownloadEncoder::sampleEntryTag($encoder->codec);
        $tag = $entry === null ? [] : ['-tag:v', $entry];

        // libvvenc numbers its frames in ticks of the encoder's time base and takes no finer one.
        $timeBase = $video->variableRate && $encoder->encoder !== 'libvvenc' ? ['-enc_time_base', '1:90000'] : [];

        return [...$timeBase, ...match ($encoder->encoder) {
            'libx264' => ['-c:v', 'libx264', '-profile:v', 'high', '-level:v', sprintf('%.1f', $level / 10), ...($threads === null ? [] : ['-threads', (string) $threads])],
            'libx265' => [
                '-c:v', 'libx265', '-profile:v', $hevcProfile, ...$tag,
                '-x265-params', sprintf('log-level=error:info=0:open-gop=0:level-idc=%.1f:high-tier=0', $level / 30) . ($threads === null ? '' : ':pools=' . $threads),
                '-dolbyvision', '0',
            ],
            'libsvtav1' => ['-c:v', 'libsvtav1', '-svtav1-params', sprintf('level=%d:%s', self::av1LevelNumber($level), self::SVT_AV1_TOLERANCE) . ($threads === null ? '' : ':lp=' . self::svtAv1Parallelism($threads)), '-dolbyvision', '0'],
            'libvvenc' => [
                '-c:v', 'libvvenc', '-pix_fmt', 'yuv420p10le', '-preset', 'faster',
                '-vvenc-params', self::VVENC_PARAMETERS,
                ...($threads === null ? [] : ['-threads', (string) $threads]),
                ...$tag,
            ],
            'h264_vaapi' => ['-c:v', 'h264_vaapi', '-profile:v', 'high', '-level', (string) $level, '-idr_interval', '0'],
            'hevc_vaapi' => ['-c:v', 'hevc_vaapi', '-profile:v', $hevcProfile, '-tier', 'main', '-level', (string) $level, '-idr_interval', '0', ...$tag],
            'av1_vaapi' => ['-c:v', 'av1_vaapi', '-tier', 'main', '-level', (string) $level],
            default => throw new InvalidArgumentException($encoder->encoder . ' makes no downloads.'),
        }];
    }

    /**
     * SVT-AV1's level of parallelism that keeps about this many threads busy; the picture is the same at
     * every level. Levels 5 and 6 hold up to twice the memory of level 4, 9 GB at 2160p, and were no
     * faster on 16 threads.
     */
    private static function svtAv1Parallelism(int $threads): int
    {
        return match (true) {
            $threads <= 1 => 1,
            $threads <= 3 => 2,
            $threads <= 6 => 3,
            default => 4,
        };
    }

    /** @return list<string> */
    private static function rateOptions(DownloadVideo $video, ChunkRate $rate): array
    {
        $control = $video->encoder->controls[$video->bitDepth][$rate->mode->value]
            ?? throw new InvalidArgumentException(sprintf('%s is not qualified for the %s mode at %d bits.', $video->encoder->encoder, $rate->mode->value, $video->bitDepth));
        $quality = (string) round($rate->quality, 2);

        return match ($control) {
            'crf' => ['-crf', $quality],
            'qp' => ['-qp', $quality],
            'icq' => ['-rc_mode', 'ICQ', '-global_quality', $quality],
            'cqp' => ['-rc_mode', 'CQP', '-global_quality', $quality],
            'qvbr' => ['-rc_mode', 'QVBR', '-global_quality', $quality, ...$rate->averageOptions()],
            'vbr' => match (true) {
                $video->encoder->encoder === 'libsvtav1' => ['-b:v', (string) $rate->bitrate],
                $video->encoder->accelerator === HardwareAccelerator::Vaapi => ['-rc_mode', 'VBR', ...$rate->averageOptions()],
                default => $rate->averageOptions(),
            },
            default => throw new InvalidArgumentException(sprintf('No download rate control %s.', $control)),
        };
    }

    /** SVT-AV1 names a level by its major and minor digits, 41 for level 4.1, where seq_level_idx counts four minors to a major. */
    private static function av1LevelNumber(int $seqLevelIdx): int
    {
        return (2 + intdiv($seqLevelIdx, 4)) * 10 + $seqLevelIdx % 4;
    }
}
