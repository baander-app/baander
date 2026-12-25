<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\ScoreBasis;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\SourceInputClauses;
use App\Transcode\Infrastructure\FFmpeg\VideoFilterBuilder;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Scores one encoded sample of a download against the source frames it was encoded from, with a
 * libvmaf v1 model, on every SUBSAMPLE-th frame.
 *
 * Both pictures are scaled with bicubic to the smaller of the model's display height and the
 * source's height, at the source's display aspect. Their timestamps become their frame numbers in
 * one time base: libvmaf's frame sync pairs frames by timestamp, and a source timed in milliseconds
 * would otherwise pair an encoded frame with the source frame before it. The source
 * is deinterlaced as the encode deinterlaces it. An HDR source of an SDR sample is tone-mapped as the
 * encode tone-maps it, by libplacebo when the encode ran it. libplacebo scales in linear light and
 * swscale does not, which VMAF would count as a loss, so libplacebo scales the source only when it
 * scaled the sample.
 *
 * A sample that keeps HDR is tone-mapped to SDR with its source, because the models are trained on
 * SDR; its score approximates the HDR picture. libplacebo does it on the scoring device at the scoring
 * frame, after both copies lose their static and dynamic HDR metadata and their Dolby Vision
 * metadata, so both take one tone curve; a profile 5 source is first reshaped as the encode reshapes
 * it, on the encode's device when no scoring device is named. Without a device, the software chain
 * tone-maps both.
 *
 * libvmaf's SpEED features refuse frames under a model's smallest side, and FFmpeg 8.1 crashes on
 * the 5d0h model there, so a frame under it is scaled up to it.
 */
final readonly class VmafScorer
{
    public const int SUBSAMPLE = 5;

    private const int TIMEOUT_SECONDS = 3600;

    public function __construct(private string $ffmpegPath = '/usr/bin/ffmpeg')
    {
    }

    public static function basis(DownloadVideo $video): ScoreBasis
    {
        return $video->hdr ? ScoreBasis::SdrApproximation : ScoreBasis::Sdr;
    }

    /**
     * The frame both pictures are scored at, with even sides.
     *
     * @return array{int, int}
     */
    public static function frame(DownloadVideo $video, VmafModel $model): array
    {
        [$sourceWidth, $sourceHeight] = $video->picture->turned($video->probe->width, $video->probe->height);
        $height = (float) min($model->displayHeight(), $sourceHeight);
        $width = $height * $video->picture->displayWidth($sourceWidth) / $sourceHeight;
        $scale = max(1.0, $model->smallestSide() / min($width, $height));
        $even = static fn (float $side): int => 2 * (int) ceil(round($side * $scale, 6) / 2);

        return [$even($width), $even($height)];
    }

    /**
     * @param Chunk $sample the source frames the sample holds, from its start
     * @param string $encoded the sample's MP4, in a directory the command may write its log into
     * @param ?LibplaceboDevice $scoring the device libplacebo tone-maps a sample that keeps HDR on
     * @param null|callable(): bool $continue asked while FFmpeg runs; false stops it
     * @return ?list<float> the score of every SUBSAMPLE-th frame, or null when $continue stopped the command
     *
     * @throws RuntimeException when FFmpeg fails or writes no score
     */
    public function score(DownloadVideo $video, Chunk $sample, string $encoded, VmafModel $model, ?LibplaceboDevice $scoring = null, ?callable $continue = null): ?array
    {
        $log = self::log($encoded);
        try {
            $result = ProcessExecutor::exec($this->command($video, $sample, $encoded, $model, $scoring), self::TIMEOUT_SECONDS, $continue);
            if ($result['code'] !== 0) {
                return $continue === null || $continue() ? throw new RuntimeException('The sample could not be scored: ' . trim($result['error'])) : null;
            }

            return self::scores((string) @file_get_contents($log));
        } finally {
            @unlink($log);
        }
    }

    /**
     * The command that scores the sample and writes libvmaf's log beside it.
     *
     * @return non-empty-list<string>
     */
    public function command(DownloadVideo $video, Chunk $sample, string $encoded, VmafModel $model, ?LibplaceboDevice $scoring = null): array
    {
        $inputs = $video->openAt($sample->startSeconds());
        $frame = self::frame($video, $model);
        $source = [
            $inputs->videoFilters,
            ...DownloadCommandBuilder::hdrColours($video),
            $video->probe->isInterlaced ? DownloadCommandBuilder::DEINTERLACE : '',
            sprintf('trim=end_frame=%d', $sample->frames),
        ];
        $profile5 = $video->picture->profile5();
        $device = self::device($video, $scoring);
        $toneMap = DownloadCommandBuilder::toneMap($video) ?? '';
        $scale = sprintf('scale=%d:%d:flags=bicubic', ...$frame);
        [$reference, $distorted] = match (true) {
            $video->hdr && $device !== null => [
                [...$source, $scale, $profile5 ? LibplaceboChain::filter(true, 'yuv420p10le') : '', self::scoringToneMap()],
                [$scale, self::scoringToneMap()],
            ],
            $device !== null => [
                [...$source, LibplaceboChain::filter(false, 'yuv420p', $video->scales() ? $frame : null, $profile5, 'catmull_rom'), $scale],
                [$scale],
            ],
            default => [[...$source, $toneMap, $scale], [$video->hdr ? $toneMap : '', $scale]],
        };
        $pair = 'settb=1/25,setpts=N,setsar=1,format=yuv420p';
        $command = [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y',
            ...($device === null ? [] : LibplaceboChain::device($device->vaapiDevice)),
            ...$inputs->videoInput,
            ...FFmpegArguments::inputClause($encoded, FFmpegInputKind::DownloadChunk),
            '-filter_complex', sprintf(
                '[1:v:0]%s[distorted];[0:V:0]%s[reference];[distorted][reference]libvmaf=model=version=%s:n_subsample=%d:shortest=1:log_fmt=json:log_path=%s',
                SourceInputClauses::chain([...$distorted, $pair]),
                SourceInputClauses::chain([...$reference, $pair]),
                $model->value,
                self::SUBSAMPLE,
                self::log($encoded),
            ),
            '-f', 'null', '-',
        ];

        return DiscInputConfinement::command($command, $video->source, [dirname($encoded)]);
    }

    /**
     * The device libplacebo scores on: the scoring device for a sample that keeps HDR, or the encode's
     * own device for a profile 5 one without it; for an SDR sample, the encode's device, if any.
     */
    private static function device(DownloadVideo $video, ?LibplaceboDevice $scoring): ?LibplaceboDevice
    {
        if (!$video->hdr) {
            return $video->libplacebo;
        }

        return $scoring ?? ($video->picture->profile5() ? $video->libplacebo : null);
    }

    /**
     * libplacebo's tone map of an HDR copy to SDR, after the copy loses the metadata that would give it
     * a tone curve of its own.
     */
    private static function scoringToneMap(): string
    {
        return SourceInputClauses::chain([
            'sidedata=mode=delete:type=DYNAMIC_HDR_PLUS',
            'sidedata=mode=delete:type=DOVI_METADATA',
            VideoFilterBuilder::HDR_METADATA_DELETION,
            LibplaceboChain::filter(false, 'yuv420p', applyDolbyVision: false),
        ]);
    }

    private static function log(string $encoded): string
    {
        $log = $encoded . '.vmaf.json';

        return preg_match('#\A[A-Za-z0-9_./-]+\z#D', $log) === 1
            ? $log
            : throw new InvalidArgumentException('A VMAF log path holds no character a filter option escapes.');
    }

    /**
     * @return list<float>
     *
     * @throws RuntimeException when the log holds no frame score
     */
    private static function scores(string $log): array
    {
        try {
            $frames = json_decode($log, true, flags: JSON_THROW_ON_ERROR)['frames'] ?? null;
        } catch (JsonException $error) {
            throw new RuntimeException('libvmaf wrote an unreadable log.', previous: $error);
        }
        $scores = [];
        foreach (is_array($frames) ? $frames : [] as $frame) {
            $score = is_array($frame) ? ($frame['metrics']['vmaf'] ?? null) : null;
            if (is_int($score) || is_float($score)) {
                $scores[] = (float) $score;
            }
        }

        return $scores === [] ? throw new RuntimeException('libvmaf scored no frame of the sample.') : $scores;
    }
}
