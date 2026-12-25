<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Domain\ValueObject\SourceFrame;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;

final class SegmentEncoder
{
    private const float SEGMENT_DURATION = 6.0; // seconds per CMAF segment
    private const float MAXIMUM_FRAME_RATE = 30.0;
    /**
     * A forced keyframe is the first frame at or after a multiple of six seconds, so a segment that
     * starts late in that interval ends up to one frame short of six seconds, and more where a
     * variable rate's frames lie further apart. FFmpeg's DASH muxer ends a video segment only at a
     * keyframe that comes at least seg_duration after the segment's start: one that comes a frame
     * early would leave a segment of twelve seconds.
     */
    private const float EARLY_KEYFRAME_FRAMES = 2.0;
    /**
     * The encoder threads a software encoder needs for a 1080p encode of film content to stay
     * ahead of real time. libx264 reached 0.72x with two threads and 1.22x with four, while
     * libx265 reached 0.70x with two pool threads and 0.76-0.87x with four; six give libx264
     * 1.62x and libx265 1.07-1.21x.
     */
    private const int SOFTWARE_VIDEO_THREADS = 6;
    /** Leads a VAAPI chain: a decoded surface passes, a software frame is uploaded in the format given. */
    private const string VAAPI_UPLOAD = 'format=%s|vaapi,hwupload';

    public function __construct(
        private readonly MediaExecutionPolicy $executionPolicy,
        private readonly EncoderProfile $encoderProfile = new EncoderProfile(
            HardwareAccelerator::None,
            'libx265',
            '',
            '',
            '',
            '',
        ),
        private readonly float $bitrateMultiplier = 1.0,
        private readonly string $ffmpegPath = '/usr/bin/ffmpeg',
    ) {
        self::assertBitrateMultiplier($bitrateMultiplier);
    }

    public static function assertBitrateMultiplier(float $multiplier): void
    {
        if (!is_finite($multiplier) || $multiplier <= 0.0) {
            throw new InvalidBitrateMultiplier($multiplier);
        }
    }

    public function getEncoderProfile(): EncoderProfile
    {
        return $this->encoderProfile;
    }

    /**
     * The encoder for a source with these demands. FFmpeg draws subtitles, and turns a picture by its
     * display matrix, only on frames in memory: a frame that stays on the device keeps lying on its side,
     * and the output has no matrix. The VAAPI chain uploads frames from memory, and VideoToolbox decodes
     * into memory. The filters of the other devices take only the device's own frames.
     */
    public function forSource(bool $burnsSubtitles, bool $turned): self
    {
        $profile = match (true) {
            !$this->encoderProfile->isHardware(), !$burnsSubtitles && !$turned => $this->encoderProfile,
            $burnsSubtitles => EncoderProfile::software('libx264'),
            $this->encoderProfile->accelerator === HardwareAccelerator::VideoToolbox => $this->encoderProfile,
            $this->encoderProfile->accelerator === HardwareAccelerator::Vaapi => $this->encoderProfile->decodingInMemory(),
            default => EncoderProfile::software('libx264'),
        };
        if ($profile === $this->encoderProfile) {
            return $this;
        }

        return new self($this->executionPolicy, $profile, $profile->isHardware() ? $this->bitrateMultiplier : 1.0, $this->ffmpegPath);
    }

    /** The tier with the rates this encoder encodes it at. */
    public function encodedTier(QualityTier $tier): QualityTier
    {
        return VideoProcessingRules::encodedTier($this->encoderProfile, $tier, $this->bitrateMultiplier);
    }

    /**
     * Build video filters based on probe result and quality tier.
     */
    public function buildVideoFilters(VideoProbeResult $probe, QualityTier $tier): string
    {
        $builder = VideoFilterBuilder::create($this->encoderProfile->accelerator);

        if ($probe->isInterlaced) {
            $builder->deinterlace();
        }

        $method = VideoProcessingRules::resolveToneMapMethod($probe, $tier);
        $builder->tonemap($probe, $method, ColorSpace::bt709(), deletesHdrMetadata: true);
        // The source quality keeps the decoded frame and its sample aspect ratio; only an odd frame,
        // which its tier rounds down to even, is scaled.
        $scaled = !$tier->isSource() || $probe->width !== $tier->width || $probe->height !== $tier->height;
        if ($scaled) {
            $builder->scale($tier);
        }

        if ($probe->framerate > self::MAXIMUM_FRAME_RATE) {
            $builder->framerate(self::MAXIMUM_FRAME_RATE);
        }
        $filters = $builder->build();
        if ($this->encoderProfile->accelerator !== HardwareAccelerator::Vaapi) {
            return $filters;
        }

        // A VAAPI encoder and its filters take only VAAPI surfaces, and the decoder hands over software
        // frames when the device cannot decode the source, such as MPEG-2 or H.264 High 10 on RDNA4.
        // hwupload uploads those and passes surfaces through, so the chain leads with it, also when it
        // is otherwise empty, as a source quality encode's is. The encoders refuse a planar 4:2:0
        // surface, so a software frame is converted to NV12 first, or to P010 when a tone map downloads
        // a 10-bit picture again, which an NV12 upload would cut to 8 bits.
        $chain = [sprintf(self::VAAPI_UPLOAD, $builder->uploadFormat()), $filters, $scaled ? self::displayShapeKept($probe, $tier) : ''];

        return implode(',', array_filter($chain, static fn (string $filter): bool => $filter !== ''));
    }

    /**
     * scale_vaapi rescales its output link's sample aspect ratio so the picture keeps its display shape,
     * but each frame keeps the ratio it came with, and the encoder writes the frame's. When the frame
     * changes shape, such as a 4:3 DVD frame of 720x480 scaled to 1280x720, setsar stamps every frame
     * with the link's ratio.
     */
    private static function displayShapeKept(VideoProbeResult $probe, QualityTier $tier): string
    {
        return $probe->width * $tier->height === $probe->height * $tier->width ? '' : 'setsar=r=sar:max=10000';
    }

    /** @param array<string, mixed> $measuredLoudness */
    public function buildAudioFiltersForProfile(
        VideoProbeResult $probe,
        AudioProfile $profile,
        array $measuredLoudness = [],
    ): string {
        if (!$probe->hasAudio()) {
            return '';
        }

        $builder = AudioFilterBuilder::create();
        $builder->downmix($probe, $profile);
        $builder->dialogueEnhancement($probe, $profile);
        $builder->loudness($profile->loudnessStandard, $measuredLoudness);
        $builder->drc($profile);
        $builder->channelLayout($profile);
        $builder->resample($probe, $profile);

        return $builder->build();
    }

    /**
     * Build the FFmpeg command for the long-lived video stream.
     *
     * Produces separate fMP4 tracks with a native DASH index and HLS playlists.
     * One process produces all video segments for a tier — no per-segment
     * re-seek or encoder re-init.
     *
     * The native index publishes actual track timing after closed media files
     * are renamed. Initialization files are validated before readiness.
     *
     * @param VideoSourceInput $source The library video source; the video and audio inputs both open it
     * @param QualityTier $tier Target quality tier
     * @param string $videoFilters FFmpeg video filter chain (-vf), may be empty
     * @param string $outputDir Directory for segment output
     * @param ?int $startSegment Starting segment number (for seek support)
     * @param int $videoStreamIndex Ordinal among source video streams excluding attached pictures (default 0)
     * @param int $audioStreamIndex Source audio stream index (default 0)
     * @param bool $hasAudio Whether the source contains an audio stream
     * @param float $sourceDuration Selected video end relative to the source clock origin; 0 when unknown
     * @param ?SubtitleBurnIn $subtitleBurnIn Subtitle drawn into the video; a disc title's is a bitmap stream of
     *                                        the title the video input opens
     * @param ?float $sourceStartTime The start time FFmpeg reads from the source opened at its head, on the
     *                                source's own clock: zero on the timeline an encode from the start
     *                                plays. A Blu-ray title with entry points is entered on that clock.
     * @param ?SourceFrame $sourceFrame The frame FFmpeg decodes the source's video to in memory, whose shape places a
     *                                  subtitle; without it the tier's
     * @return list<string> FFmpeg argument array (bypasses shell entirely via proc_open array form)
     */
    public function buildStreamArgs(
        VideoSourceInput $source,
        QualityTier $tier,
        string $videoFilters,
        string $outputDir,
        ?int $startSegment = null,
        int $videoStreamIndex = 0,
        int $audioStreamIndex = 0,
        ?AudioProfile $audioProfile = null,
        string $audioFilters = '',
        bool $hasAudio = true,
        float $sourceFrameRate = 0.0,
        ?float $sourceTimestampOrigin = null,
        float $sourceDuration = 0.0,
        ?AacImplementation $aacImplementation = null,
        ?string $sourceAudioCodec = null,
        int $audioOffsetMs = 0,
        ?SubtitleBurnIn $subtitleBurnIn = null,
        ?float $sourceStartTime = null,
        ?SourceFrame $sourceFrame = null,
    ): array {
        if ($subtitleBurnIn !== null && $source->isDisc() && !$subtitleBurnIn->bitmap) {
            throw new \InvalidArgumentException('A disc title burns in only a bitmap stream of its own.');
        }
        $encoder = $this->forSource($subtitleBurnIn !== null, $sourceFrame->turned ?? false);
        if ($encoder !== $this) {
            return $encoder->buildStreamArgs(...func_get_args());
        }
        $inputs = SourceInputClauses::open(
            $source,
            max(0, $startSegment ?? 0) * self::SEGMENT_DURATION,
            $videoFilters,
            $audioFilters,
            $hasAudio,
            $sourceFrameRate,
            $sourceTimestampOrigin,
            $audioOffsetMs,
            $sourceStartTime,
        );
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
        if (!is_finite($sourceDuration) || $sourceDuration < 0.0) {
            throw new \InvalidArgumentException('Invalid source duration.');
        }
        $sparse = $inputs->sparse;
        $sourceStart = $inputs->sourceStart;
        $videoFilters = $inputs->videoFilters;
        $audioFilters = $inputs->audioFilters;
        // Pad and trim audio to the selected video's end. FFmpeg 7's -shortest
        // holds up to ten seconds of frames before publication and drops the
        // final audio frame that crosses the video end; it remains only for
        // callers that cannot name that end.
        $audioEnd = $sourceDuration > $sourceStart ? $sourceDuration - $sourceStart : null;
        if ($hasAudio) {
            $audioFilters = ($audioFilters === '' ? '' : $audioFilters . ',') . 'aresample=first_pts=0,apad=packet_size=1024'
                . ($audioEnd === null ? '' : sprintf(':whole_dur=%1$.6f,atrim=end=%1$.6f', $audioEnd));
        }
        $encoderFlags = self::streamEncoderFlags($this->encoderProfile->encoder, $sparse, $sourceFrameRate);
        $shortestVideoSegment = self::SEGMENT_DURATION
            - self::EARLY_KEYFRAME_FRAMES / self::encodedFrameRate($sparse, $sourceFrameRate);
        $adaptationSets = [
            sprintf('id=0,seg_duration=%.3F,streams=v', $shortestVideoSegment),
            ...($hasAudio ? ['id=1,streams=a'] : []),
        ];
        // libx264, libx265 and libvvenc each run their own encoder pool.
        $videoThreads = in_array($this->encoderProfile->encoder, ['libx264', 'libx265', 'libvvenc'], true) ? self::SOFTWARE_VIDEO_THREADS : 2;
        $segmentDuration = (int) ceil(self::SEGMENT_DURATION);

        $args = [
            $this->ffmpegPath,
            '-hide_banner',
            '-nostats',
            '-loglevel',
            'error',
            '-y',
            '-threads', $sparse ? '1' : '2',
            '-filter_threads', '1',
            '-filter_complex_threads', '1',
        ];

        if ($this->encoderProfile->accelerator === HardwareAccelerator::Vaapi) {
            // hwupload needs a device that exists before the inputs open. Named by its path, it is also
            // the device -hwaccel_device names, so decoding and filtering share one VAAPI connection.
            $device = $this->encoderProfile->hwaccelDevice;
            $name = $device === '' ? 'vaapi' : $device;
            array_push($args, '-init_hw_device', 'vaapi=' . $name . ($device === '' ? '' : ':' . $device), '-filter_hw_device', $name);
        }
        array_push($args, ...FFmpegArguments::input($this->encoderProfile));

        array_push($args, ...$inputs->videoInput);

        // Independent audio EOF lets silence publish before video ends.
        if ($hasAudio) {
            array_push($args, '-threads', '2', '-vn', '-sn', '-dn', ...$inputs->audioSeek);
            // The selected AAC decoder, scoped to the mapped audio stream: an
            // unscoped -c:a would relabel every audio stream of the input.
            if ($aacImplementation !== null && $sourceAudioCodec === 'aac') {
                array_push($args, sprintf('-c:a:%d', $audioStreamIndex), $aacImplementation->decoderName());
            }
            array_push($args, ...$inputs->audioInput);
        }

        if ($subtitleBurnIn?->bitmap && !$source->isDisc()) {
            array_push($args, ...StreamBurnInFilters::imageInput($subtitleBurnIn, $sourceStart, $sourceTimestampOrigin));
        }

        $video = sprintf('0:V:%d', $videoStreamIndex);
        // One encoder process produces separate video and available audio tracks.
        $args[] = '-map';
        $args[] = $subtitleBurnIn?->bitmap ? '[burned]' : $video;
        if ($hasAudio) {
            $args[] = '-map';
            $args[] = sprintf('1:a:%d', $audioStreamIndex);
        }

        if ($encoderFlags !== '') {
            array_push($args, ...FFmpegArguments::flags($encoderFlags));
        }
        if ($sparse) {
            array_push($args, '-bf:v', '0');
            if ($this->encoderProfile->encoder === 'libx264') {
                array_push($args, '-rc-lookahead:v', '0');
            }
        }

        if ($hasAudio) {
            $audioProfile ??= AudioProfile::streamingStereo();
            $args[] = '-c:a';
            $args[] = match ($audioProfile->codec) {
                'opus' => 'libopus',
                'aac' => ($aacImplementation ?? AacImplementation::Ffmpeg)->encoderName(),
                default => $audioProfile->codec,
            };
            $args[] = '-b:a';
            $args[] = (string) $audioProfile->bitrate;
            $args[] = '-ac';
            $args[] = (string) $audioProfile->channelCount;
            $args[] = '-ar';
            $args[] = (string) $audioProfile->sampleRate;
        }
        $args[] = '-threads:v';
        $args[] = (string) $videoThreads;
        if ($hasAudio) {
            $args[] = '-threads:a';
            $args[] = '1';
        }
        if ($hasAudio) {
            $args[] = '-af';
            $args[] = $audioFilters;
        }

        array_push($args, ...FFmpegArguments::flags(VideoProcessingRules::rateControlFlags($this->encoderProfile->encoder, $this->encodedTier($tier))));

        if ($subtitleBurnIn?->bitmap) {
            // A disc title's stream comes from the video input and shares its entry and its shift.
            [$input, $shift] = $source->isDisc()
                ? [0, $inputs->videoShift + $subtitleBurnIn->offsetMs / 1000]
                : [$hasAudio ? 2 : 1, 0.0];
            $image = sprintf('[%d:%d]', $input, $subtitleBurnIn->streamIndex);
            array_push($args, '-filter_complex', StreamBurnInFilters::image($subtitleBurnIn, "[$video]", $image, $videoFilters, $tier, $sourceFrame, $shift));
        } elseif ($subtitleBurnIn !== null) {
            array_push($args, '-vf', StreamBurnInFilters::script($subtitleBurnIn, $videoFilters, $sourceFrame, $sourceStart));
        } elseif ($videoFilters !== '') {
            array_push($args, '-vf', $videoFilters);
        }

        if ($hasAudio) {
            // Padded audio is cheap and runs ahead of the movie. Strict interleaving
            // keeps the DASH muxer from flushing audio before the first video packet,
            // which otherwise cuts empty and fragmentary leading audio segments.
            array_push($args, '-max_interleave_delta', '0');
            if ($audioEnd === null) {
                $args[] = '-shortest';
            }
        }

        // Signed composition offsets avoid video edit-list shifts in HLS tracking while retaining AAC priming.
        array_push(
            $args,
            '-f',
            'dash',
            '-seg_duration',
            (string) $segmentDuration,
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
            implode(' ', $adaptationSets),
            '-init_seg_name',
            'init-$RepresentationID$.mp4',
            '-media_seg_name',
            'track-$RepresentationID$-seg-$Number%05d$.m4s',
            rtrim($outputDir, '/') . '/manifest.mpd',
        );

        return $args;
    }

    /**
     * The encoder's codec flags with the thread pools a stream encode bounds. libx265 and SVT maintain
     * pools independently of FFmpeg's thread limit. Six encoder threads keep both libx264 and libx265
     * encodes of 1080p film content ahead of real time; four reach only 0.76-1.22x and two 0.70-0.72x.
     */
    public static function streamEncoderFlags(string $encoder, bool $sparse = false, float $sourceFrameRate = 0.0): string
    {
        $x265Limits = sprintf('pools=%d:frame-threads=2:log-level=error', self::SOFTWARE_VIDEO_THREADS);
        if ($sparse && $encoder === 'libx265') {
            $x265Limits .= ':rc-lookahead=0';
        }
        if ($encoder === 'libvvenc') {
            $framesPerSegment = self::SEGMENT_DURATION * self::encodedFrameRate($sparse, $sourceFrameRate);
            $intraPeriod = max(1, (int) round($framesPerSegment));

            return str_replace('IntraPeriod=180', 'IntraPeriod=' . $intraPeriod, VideoProcessingRules::codecFlags($encoder));
        }

        return str_replace(
            ['log-level=error', 'fast-decode=1'],
            [$x265Limits, 'lp=2:fast-decode=1'],
            VideoProcessingRules::codecFlags($encoder),
        );
    }

    /** The frame rate a stream encode writes: a sparse source runs at one frame per second, an unknown rate counts as the maximum. */
    private static function encodedFrameRate(bool $sparse, float $sourceFrameRate): float
    {
        return match (true) {
            $sparse => 1.0,
            $sourceFrameRate > 0.0 && $sourceFrameRate <= self::MAXIMUM_FRAME_RATE => $sourceFrameRate,
            default => self::MAXIMUM_FRAME_RATE,
        };
    }

    /** A path as the value of a filter option inside a filter graph. */
    public static function filterPath(string $path): string
    {
        // One escape layer belongs to the option parser, another to the filtergraph parser.
        $option = str_replace(['\\', "'", ':'], ['\\\\', "\\'", '\\:'], $path);
        return str_replace(['\\', "'", '[', ']', ',', ';'], ['\\\\', "\\'", '\\[', '\\]', '\\,', '\\;'], $option);
    }

    public static function getSegmentDuration(): float
    {
        return self::SEGMENT_DURATION;
    }
}
