<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;

final class SegmentEncoder
{
    private const float SEGMENT_DURATION = 6.0; // seconds per CMAF segment
    private const int X265_POOL_THREADS = 6;
    /** Leads a VAAPI chain: a decoded surface passes, a software frame is uploaded as NV12. */
    private const string VAAPI_UPLOAD = 'format=nv12|vaapi,hwupload';

    public function __construct(
        private readonly MediaExecutionPolicy $executionPolicy,
        private readonly FFmpegPortInterface $ffmpeg,
        private readonly TranscodeStoragePortInterface $storage,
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
    }

    /**
     * Encode the init segment for a job.
     */
    public function getEncoderProfile(): EncoderProfile
    {
        return $this->encoderProfile;
    }

    public function forSubtitleBurnIn(): self
    {
        return $this->encoderProfile->isHardware()
            ? new self($this->executionPolicy, $this->ffmpeg, $this->storage, EncoderProfile::software('libx264'), 1.0, $this->ffmpegPath)
            : $this;
    }

    public function encodeInit(TranscodeJob $job, string $sourcePath): string
    {
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
        $tier = $job->getQualityTier();
        $initPath = $this->storage->resolveInitSegmentPath($job->getVideoId(), $tier);

        return $this->ffmpeg->encodeInitSegment($sourcePath, $tier, $initPath);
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
        $builder->tonemap($probe, $method, ColorSpace::bt709());
        // The source quality keeps the decoded frame and its sample aspect ratio; only an odd frame,
        // which its tier rounds down to even, is scaled.
        $scaled = !$tier->isSource() || $probe->width !== $tier->width || $probe->height !== $tier->height;
        if ($scaled) {
            $builder->scale($tier);
        }

        if ($probe->framerate > 0 && $probe->framerate > 30.0) {
            $builder->framerate(30.0);
        }
        $filters = $builder->build();
        if ($this->encoderProfile->accelerator !== HardwareAccelerator::Vaapi) {
            return $filters;
        }

        // A VAAPI encoder and its filters take only VAAPI surfaces, and the decoder hands over software
        // frames when the device cannot decode the source's codec, such as MPEG-2 on RDNA4. hwupload
        // uploads those and passes surfaces through, so the chain leads with it, also when it is
        // otherwise empty, as a source quality encode's is. The encoders refuse a planar 4:2:0 surface,
        // so a software frame is converted to NV12 first.
        $chain = [self::VAAPI_UPLOAD, $filters, $scaled ? self::displayShapeKept($probe, $tier) : ''];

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

    /**
     * Build audio filters based on probe result, session audio profile, and optional measured loudness.
     */
    /**
     * @param array<string, mixed> $measuredLoudness
     */
    public function buildAudioFilters(
        VideoProbeResult $probe,
        TranscodeSession $session,
        array $measuredLoudness = [],
    ): string {
        return $this->buildAudioFiltersForProfile($probe, $session->getAudioProfile(), $measuredLoudness);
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
    ): array {
        if ($subtitleBurnIn !== null && $source->isDisc() && !$subtitleBurnIn->bitmap) {
            throw new \InvalidArgumentException('A disc title burns in only a bitmap stream of its own.');
        }
        if ($subtitleBurnIn !== null && $this->encoderProfile->isHardware()) {
            return $this->forSubtitleBurnIn()->buildStreamArgs(...func_get_args());
        }
        if ($audioOffsetMs < -10000 || $audioOffsetMs > 10000 || (!$hasAudio && $audioOffsetMs !== 0)) {
            throw new \InvalidArgumentException('Invalid source audio correction.');
        }
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
        if ($sourceTimestampOrigin !== null && (!is_finite($sourceTimestampOrigin) || $sourceTimestampOrigin < 0.0)) {
            throw new \InvalidArgumentException('Invalid source timestamp origin.');
        }
        $dvd = $source->isDvdTitle();
        if ($dvd && $sourceTimestampOrigin !== null) {
            throw new \InvalidArgumentException('A DVD title timeline starts at zero.');
        }
        if (!is_finite($sourceDuration) || $sourceDuration < 0.0) {
            throw new \InvalidArgumentException('Invalid source duration.');
        }
        if ($sourceStartTime !== null && (!is_finite($sourceStartTime) || $sourceStartTime < 0.0)) {
            throw new \InvalidArgumentException('Invalid source start time.');
        }
        $sparse = is_finite($sourceFrameRate) && $sourceFrameRate > 0.0 && $sourceFrameRate < 1.0;
        $seeking = $startSegment !== null && $startSegment > 0;
        // A Blu-ray title's time seek searches the whole title; one with entry points is entered by offset.
        $bluray = $seeking && $source->entersByOffset() && $sourceStartTime !== null && $sourceTimestampOrigin === null;
        $sourceStart = $seeking ? $startSegment * self::SEGMENT_DURATION : 0.0;
        // Seek the audio source before applying its source-clock correction.
        // Positive correction retains the preceding content at a video seek;
        // only a source-start clamp introduces leading silence.
        $audioOffset = $audioOffsetMs / 1000;
        $audioStart = max(0.0, $sourceStart - $audioOffset - ($sparse && $seeking ? 1 / $sourceFrameRate : 0.0));
        if ($sparse) {
            $videoFilters = ($videoFilters === '' ? '' : $videoFilters . ',') . 'fps=1:start_time=0:round=up';
            if ($seeking && $hasAudio) {
                $audioFilters = 'atrim=start=0' . ($audioFilters === '' ? '' : ',' . $audioFilters);
            }
        }
        $videoInput = $audioInput = null;
        if ($dvd) {
            [$videoInput, $lead] = self::dvdTitleOpening($source, $sourceStart, 0.0, 'trim', 'setpts');
            $videoFilters = implode(',', array_filter([$lead, $videoFilters], static fn(string $filter): bool => $filter !== ''));
            [$audioInput, $lead] = self::dvdTitleOpening($source, $audioStart, $audioStart - $sourceStart + $audioOffset, 'atrim', 'asetpts');
            $audioFilters = implode(',', array_filter([$lead, $audioFilters], static fn(string $filter): bool => $filter !== ''));
        } elseif ($bluray) {
            // Timestamps stay on the title's clock, shifted so that the start plays at zero.
            $clock = $sourceStartTime + $sourceStart;
            $videoInput = ['-copyts', ...self::blurayTitleOpening($source, $sourceStart, $clock)];
            $videoFilters = implode(',', array_filter(['trim=start=0', $videoFilters], static fn(string $filter): bool => $filter !== ''));
            $audioInput = self::blurayTitleOpening($source, $audioStart, $clock - $audioOffset);
            $lead = sprintf('atrim=start=%.6f', $audioStart - $sourceStart + $audioOffset);
            $audioFilters = implode(',', array_filter([$lead, $audioFilters], static fn(string $filter): bool => $filter !== ''));
        }
        // Pad and trim audio to the selected video's end. FFmpeg 7's -shortest
        // holds up to ten seconds of frames before publication and drops the
        // final audio frame that crosses the video end; it remains only for
        // callers that cannot name that end.
        $audioEnd = $sourceDuration > $sourceStart ? $sourceDuration - $sourceStart : null;
        if ($hasAudio) {
            $audioFilters = ($audioFilters === '' ? '' : $audioFilters . ',') . 'aresample=first_pts=0,apad=packet_size=1024'
                . ($audioEnd === null ? '' : sprintf(':whole_dur=%1$.6f,atrim=end=%1$.6f', $audioEnd));
        }
        $encoderFlags = VideoProcessingRules::codecFlags($this->encoderProfile->encoder);
        // libx265 and SVT maintain pools independently of FFmpeg's thread limit.
        // A 1080p libx265 encode of film content needs six pool threads to stay
        // ahead of real time on its own (1.07-1.21x); four reach only 0.76-0.87x.
        // libx264 keeps two encoder threads.
        $videoThreads = $this->encoderProfile->encoder === 'libx265' ? self::X265_POOL_THREADS : 2;
        $x265Limits = sprintf('pools=%d:frame-threads=2:log-level=error', self::X265_POOL_THREADS);
        if ($sparse && $this->encoderProfile->encoder === 'libx265') {
            $x265Limits .= ':rc-lookahead=0';
        }
        $encoderFlags = str_replace(
            ['log-level=error', 'fast-decode=1'],
            [$x265Limits, 'lp=2:fast-decode=1'],
            $encoderFlags,
        );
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

        // A DVD title, or a Blu-ray title with entry points, is entered where its timeline is known
        // exactly; its filters place the start.
        $entered = $dvd || $bluray;
        $seekInput = !$entered && $seeking && !($sourceTimestampOrigin !== null && $sparse && $sourceStart < 1 / $sourceFrameRate);
        if ($sourceTimestampOrigin !== null) {
            array_push(
                $args,
                '-copyts',
                '-seek_timestamp',
                '1',
                '-itsoffset',
                sprintf(
                    '%.6f',
                    -($sourceTimestampOrigin + $sourceStart),
                ),
            );
        }
        if ($seekInput) {
            $args[] = '-ss';
            $args[] = sprintf('%.6f', ($sourceTimestampOrigin ?? 0.0) + $sourceStart);
            if ($sparse) {
                $args[] = '-noaccurate_seek';
            }
        }

        array_push($args, ...($videoInput ?? FFmpegArguments::videoSourceClause($source)));

        // Independent audio EOF lets silence publish before video ends. Sparse
        // video cues can follow newer audio packets, so retain one frame interval
        // of audio preroll without changing the generation's clock.
        if ($hasAudio) {
            array_push($args, '-threads', '2', '-vn', '-sn', '-dn');
            if ($sourceTimestampOrigin !== null) {
                array_push(
                    $args,
                    '-seek_timestamp',
                    '1',
                    '-itsoffset',
                    sprintf(
                        '%.6f',
                        -($sourceTimestampOrigin + $sourceStart) + $audioOffset,
                    ),
                );
            } elseif (!$entered && $audioStart - $sourceStart + $audioOffset !== 0.0) {
                array_push($args, '-itsoffset', sprintf('%.6f', $audioStart - $sourceStart + $audioOffset));
            }
            if (!$entered && $audioStart > 0.0) {
                array_push($args, '-ss', sprintf('%.6f', ($sourceTimestampOrigin ?? 0.0) + $audioStart));
                if ($sparse) {
                    $args[] = '-noaccurate_seek';
                }
            }
            // The selected AAC decoder, scoped to the mapped audio stream: an
            // unscoped -c:a would relabel every audio stream of the input.
            if ($aacImplementation !== null && $sourceAudioCodec === 'aac') {
                array_push($args, sprintf('-c:a:%d', $audioStreamIndex), $aacImplementation->decoderName());
            }
            array_push($args, ...($audioInput ?? FFmpegArguments::videoSourceClause($source)));
        }

        if ($subtitleBurnIn?->bitmap && !$source->isDisc()) {
            // Read from the beginning: a seek may land inside a cue whose packet precedes it.
            array_push($args, '-itsoffset', sprintf('%.6f', -(($sourceTimestampOrigin ?? 0.0) + $sourceStart) + $subtitleBurnIn->offsetMs / 1000));
            array_push($args, ...FFmpegArguments::inputClause($subtitleBurnIn->path, FFmpegInputKind::LibraryVideo));
        }

        // One encoder process produces separate video and available audio tracks.
        $args[] = '-map';
        $args[] = $subtitleBurnIn?->bitmap ? '[burned]' : sprintf('0:V:%d', $videoStreamIndex);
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

        array_push($args, ...FFmpegArguments::flags(VideoProcessingRules::rateControlFlags($this->encoderProfile->encoder, $tier)));

        if ($subtitleBurnIn !== null) {
            if ($subtitleBurnIn->bitmap) {
                $subtitle = sprintf('[%d:%d]', $source->isDisc() ? 0 : ($hasAudio ? 2 : 1), $subtitleBurnIn->streamIndex);
                $filters = '';
                // A disc title's stream comes from the video input and shares its entry, so it is drawn
                // before the lead filters move both; a correction moves the stream itself.
                if ($source->isDisc() && $subtitleBurnIn->offsetMs !== 0) {
                    $filters = sprintf('%ssetpts=PTS%+.6f/TB[subtitle];', $subtitle, $subtitleBurnIn->offsetMs / 1000);
                    $subtitle = '[subtitle]';
                }
                $filters .= sprintf('[0:V:%d]%soverlay=eof_action=pass:shortest=0', $videoStreamIndex, $subtitle);
                $filters .= ($videoFilters === '' ? '' : ',' . $videoFilters) . '[burned]';
                array_push($args, '-filter_complex', $filters);
            } else {
                $subtitle = 'subtitles=filename=' . self::filterPath($subtitleBurnIn->path);
                if ($subtitleBurnIn->fontsDirectory !== null) {
                    $subtitle .= ':fontsdir=' . self::filterPath($subtitleBurnIn->fontsDirectory);
                }
                // Prepared subtitle timestamps use the source clock; each generation starts at zero.
                $subtitle = sprintf('setpts=PTS+%.6f/TB,', $sourceStart - $subtitleBurnIn->offsetMs / 1000) . $subtitle . sprintf(',setpts=PTS-%.6f/TB', $sourceStart - $subtitleBurnIn->offsetMs / 1000);
                $videoFilters = $subtitle . ($videoFilters === '' ? '' : ',' . $videoFilters);
                array_push($args, '-vf', $videoFilters);
            }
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
            $hasAudio ? 'id=0,streams=v id=1,streams=a' : 'id=0,streams=v',
            '-init_seg_name',
            'init-$RepresentationID$.mp4',
            '-media_seg_name',
            'track-$RepresentationID$-seg-$Number%05d$.m4s',
            rtrim($outputDir, '/') . '/manifest.mpd',
        );

        return $args;
    }

    /**
     * Encode a single segment.
     */
    public function encodeSegment(
        TranscodeJob $job,
        TranscodeSession $session,
        string $sourcePath,
        int $segmentIndex,
        float $startTime,
        string $videoFilters,
        string $audioFilters,
    ): string {
        $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
        $tier = $job->getQualityTier();
        $outputPath = $this->storage->resolveSegmentPath($job->getVideoId(), $tier, $segmentIndex);

        $this->ffmpeg->encodeSegment(
            sourcePath: $sourcePath,
            startTime: $startTime,
            duration: self::SEGMENT_DURATION,
            qualityTier: $tier,
            audioProfile: $session->getAudioProfile()->jsonSerialize(),
            videoFilters: $videoFilters,
            audioFilters: $audioFilters,
            outputPath: $outputPath,
        );

        return $outputPath;
    }

    /**
     * Apply bitrate multiplier to a quality tier for hardware encoding.
     * Returns a new QualityTier with adjusted bitrates.
     */
    public function applyBitrateMultiplier(QualityTier $tier): QualityTier
    {
        if ($this->bitrateMultiplier === 1.0) {
            return $tier;
        }

        return new QualityTier(
            name: $tier->name,
            height: $tier->height,
            width: $tier->width,
            videoBitrate: (int) round($tier->videoBitrate * $this->bitrateMultiplier),
            maxBitrate: (int) round($tier->maxBitrate * $this->bitrateMultiplier),
            bufferSize: (int) round($tier->bufferSize * $this->bitrateMultiplier),
            codec: $tier->codec,
            rfc6381Codec: $tier->rfc6381Codec,
        );
    }

    /**
     * Opens a DVD title where it can be entered exactly before a source position, and returns that
     * input with the filters that drop what precedes the position and move the position to `$shift`
     * on the output timeline.
     *
     * The dvdvideo demuxer stamps the first keyframe it reads after a time search with the requested
     * time. libdvdnav interpolates the VOBU from the cell's block range, so a search lands exactly only
     * at the entry points the disc reader lists; a chapter entry starts the timeline at zero on the
     * chapter's first keyframe. The filters shift the timestamps because FFmpeg treats a negative
     * input offset on a demuxer with timestamp discontinuities as an inter-stream discontinuity and
     * removes it.
     *
     * @param 'trim'|'atrim' $trim
     * @param 'setpts'|'asetpts' $setpts
     * @return array{list<string>, string} the input options and clause, and the filters that lead its chain
     */
    private static function dvdTitleOpening(VideoSourceInput $source, float $position, float $shift, string $trim, string $setpts): array
    {
        [$chapter, $search, $entryStart] = $source->entryAt($position);
        $lead = $position - $entryStart;
        $filters = $position > 0.0 && $lead >= 0.0 ? [sprintf('%s=start=%.6f', $trim, $lead)] : [];
        $delta = round($shift - $lead, 6);
        if ($delta !== 0.0) {
            $filters[] = sprintf('%s=PTS%+.6f/TB', $setpts, $delta);
        }
        $seek = $search === null ? [] : ['-ss', sprintf('%.6f', $search)];

        return [[...$seek, ...FFmpegArguments::videoSourceClause($source, $chapter)], implode(',', $filters)];
    }

    /**
     * Opens a Blu-ray title at the latest entry point before a source position, with its timestamps
     * moved so that `$clock` on the title's clock plays at zero; the caller's trim drops what precedes.
     *
     * FFmpeg's bluray protocol answers a byte seek with libbluray's seek to the access unit at or before
     * the offset but records the offset it asked for, so a time seek's search over the stream reads
     * the wrong bytes at every step and can read the title many times over. Skipped initial bytes are
     * one byte seek, which an entry point's offset turns into an exact one.
     *
     * @return list<string> the input options and clause
     */
    private static function blurayTitleOpening(VideoSourceInput $source, float $position, float $clock): array
    {
        $entry = $source->blurayEntryBefore($position);

        return [
            '-itsoffset',
            sprintf('%.6f', -$clock),
            ...($entry === null ? [] : ['-skip_initial_bytes', (string) $entry['offset']]),
            ...FFmpegArguments::videoSourceClause($source),
        ];
    }

    private static function filterPath(string $path): string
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
