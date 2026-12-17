<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\ScoreBasis;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Infrastructure\FFmpeg\DiscInputConfinement;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFmpegInputKind;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\SourceInputClauses;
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
 * encode tone-maps it. A sample that keeps HDR is tone-mapped to SDR with its source by the same
 * software chain, because the models are trained on SDR; its score approximates the HDR picture.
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
        $probe = $video->probe;
        $height = (float) min($model->displayHeight(), $probe->height);
        $width = $height * $video->picture->displayWidth($probe->width) / $probe->height;
        $scale = max(1.0, $model->smallestSide() / min($width, $height));
        $even = static fn (float $side): int => 2 * (int) ceil(round($side * $scale, 6) / 2);

        return [$even($width), $even($height)];
    }

    /**
     * @param Chunk $sample the source frames the sample holds, from its start
     * @param string $encoded the sample's MP4, in a directory the command may write its log into
     * @param null|callable(): bool $continue asked while FFmpeg runs; false stops it
     * @return ?list<float> the score of every SUBSAMPLE-th frame, or null when $continue stopped the command
     *
     * @throws RuntimeException when FFmpeg fails or writes no score
     */
    public function score(DownloadVideo $video, Chunk $sample, string $encoded, VmafModel $model, ?callable $continue = null): ?array
    {
        $log = $encoded . '.vmaf.json';
        if (preg_match('#\A[A-Za-z0-9_./-]+\z#D', $log) !== 1) {
            throw new InvalidArgumentException('A VMAF log path holds no character a filter option escapes.');
        }
        $inputs = SourceInputClauses::open(
            $video->source,
            $sample->startSeconds(),
            hasAudio: false,
            sourceTimestampOrigin: $video->probe->sourceTimestampOrigin,
            sourceStartTime: $video->sourceStartTime,
        );
        [$width, $height] = self::frame($video, $model);
        $toneMap = DownloadCommandBuilder::toneMap($video) ?? '';
        $fit = sprintf('settb=1/25,setpts=N,scale=%d:%d:flags=bicubic,setsar=1,format=yuv420p', $width, $height);
        $reference = SourceInputClauses::chain([
            $inputs->videoFilters,
            $video->probe->isInterlaced ? 'bwdif=mode=send_frame' : '',
            sprintf('trim=end_frame=%d', $sample->frames),
            $toneMap,
            $fit,
        ]);
        $distorted = SourceInputClauses::chain([$video->hdr ? $toneMap : '', $fit]);
        $command = [
            $this->ffmpegPath, '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y',
            ...$inputs->videoInput,
            ...FFmpegArguments::inputClause($encoded, FFmpegInputKind::DownloadChunk),
            '-filter_complex', sprintf(
                '[1:v:0]%s[distorted];[0:V:0]%s[reference];[distorted][reference]libvmaf=model=version=%s:n_subsample=%d:shortest=1:log_fmt=json:log_path=%s',
                $distorted,
                $reference,
                $model->value,
                self::SUBSAMPLE,
                $log,
            ),
            '-f', 'null', '-',
        ];
        try {
            $result = ProcessExecutor::exec(DiscInputConfinement::command($command, $video->source, [dirname($encoded)]), self::TIMEOUT_SECONDS, $continue);
            if ($result['code'] !== 0) {
                return $continue === null || $continue() ? throw new RuntimeException('The sample could not be scored: ' . trim($result['error'])) : null;
            }

            return self::scores((string) @file_get_contents($log));
        } finally {
            @unlink($log);
        }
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
