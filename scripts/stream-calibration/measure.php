#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Measures one title with one stream encoder and appends a JSON line per factor to the results file:
 *
 *   measure.php <title> <encoder> <tier> <factor>...
 *
 * It encodes two samples with the command a stream runs, at the tier's rates times the factor, and scores
 * them against the source with VMAF at the source's height. scripts/download-calibration/corpus.sh builds
 * the titles. Run it in the worker image, and run libx265 at the factor 1 for every title and tier, with the
 * same --samples and --seconds as the other encoders: that is the reference factors.php compares with. A line
 * that is in the results file already is not measured again.
 *
 * Options: --results=<file> --work=<directory> --samples=<n> --seconds=<n> --vaapi=<device node>. A VAAPI
 * encoder gets pictures scaled in software, as the software encoders do: the card's scaler lowers the score
 * at any bitrate, so its loss is not part of a factor.
 */

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const SEGMENT_SECONDS = 6;

$options = [
    'results' => '/results/results.jsonl',
    'work' => '/tmp/stream-calibration',
    'samples' => '2',
    'seconds' => '36',
];
$arguments = [];
foreach (array_slice($_SERVER['argv'], 1) as $argument) {
    if (str_starts_with($argument, '--')) {
        [$name, $value] = [...explode('=', substr($argument, 2), 2), ''];
        $options[$name] = $value;
    } else {
        $arguments[] = $argument;
    }
}
[$path, $encoder, $tierName] = $arguments;
$samples = (int) $options['samples'];
$seconds = (int) $options['seconds'];
$files = new Filesystem();

/** @param list<string> $command */
$run = static function (array $command): string {
    $process = new Process($command, timeout: 7200);

    return $process->mustRun()->getOutput();
};
$videoEntry = static fn(string $file, string $entry, string ...$options): string => $run([
    'ffprobe', '-v', 'error', ...array_values($options), '-select_streams', 'V:0',
    '-show_entries', 'stream=' . $entry, '-of', 'default=nokey=1:noprint_wrappers=1', $file,
]) |> trim(...);

$probe = new FFprobeAdapter(new JsonEncoder())->probeVideo($path);
// A stream encodes at most 30 frames per second, so its frames would not line up with the title's.
$probe->framerate <= 30.0 || throw new InvalidArgumentException($path . ' has more than 30 frames per second.');
$tier = QualityTier::fromString($tierName);
$profile = EncoderProfile::fromEncoderName($encoder, $options['vaapi'] ?? '');
$hardware = isset($options['vaapi']) ? new HardwareEncoder('vaapi', $options['vaapi']) : null;
$segments = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile(hardware: $hardware)), $profile);
$lastSegment = intdiv((int) $probe->duration - $seconds - SEGMENT_SECONDS, SEGMENT_SECONDS);

$height = min(1080, $probe->height);
$width = 2 * (int) round($probe->width * $height / $probe->height / 2);
$compared = sprintf('scale=%d:%d:flags=bicubic,settb=1/25,setpts=N,setsar=1,format=yuv420p', $width, $height);
// Rounded time stamps would pair a frame with its neighbour, so the source gets its nominal rate from time zero.
$steady = sprintf('fps=%s:start_time=0', $videoEntry($path, 'r_frame_rate'));

$scanned = [
    'title' => basename($path),
    'encoder' => $encoder,
    'tier' => $tierName,
    'samples' => $samples,
    'seconds' => $seconds,
];
$measured = [];
$earlier = is_file($options['results']) ? file($options['results'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
foreach ($earlier ?: [] as $line) {
    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if (array_intersect_key($row, $scanned) === $scanned) {
        $measured[] = (float) $row['factor'];
    }
}
foreach (array_slice($arguments, 3) as $argument) {
    $factor = (float) $argument;
    if (in_array($factor, $measured, true)) {
        continue;
    }
    $withoutEncodersFactor = $factor / $profile->streamRateFactor();
    $scaled = $tier->withRatesTimes($withoutEncodersFactor);
    $bytes = $frames = 0;
    $encodeSeconds = 0.0;
    $scores = [];
    foreach (range(0, $samples - 1) as $sample) {
        $directory = $options['work'] . '/' . (random_bytes(6) |> bin2hex(...));
        $files->mkdir($directory);
        $startSegment = (int) round(($sample + 0.5) / $samples * $lastSegment);
        $command = $segments->buildStreamArgs(
            VideoSourceInput::file($path),
            $scaled,
            $segments->buildVideoFilters($probe, $scaled),
            $directory,
            $startSegment,
            hasAudio: false,
            sourceFrameRate: $probe->framerate,
        );
        if ($hardware !== null) {
            $filters = array_search('-vf', $command, true) + 1;
            $command[$filters] = str_replace(
                sprintf('scale_vaapi=%d:%d', $tier->width, $tier->height),
                sprintf('hwdownload,format=nv12,scale=%d:%d:flags=bicubic,hwupload', $tier->width, $tier->height),
                $command[$filters],
                $replaced,
            );
            $replaced === 1 || throw new RuntimeException('No scale_vaapi filter in ' . $command[$filters]);
            // The MP4 muxer drops the parameter sets hevc_vaapi's slices follow unless the tag is hev1.
            $command = array_map(static fn(string $part): string => $part === 'hvc1' ? 'hev1' : $part, $command);
        }
        array_splice($command, array_search('dash', $command, true) - 1, 0, ['-t', (string) $seconds]);
        $began = hrtime(true);
        $run($command);
        $encodeSeconds += (hrtime(true) - $began) / 1e9;

        $parts = glob($directory . '/track-0-seg-*.m4s') ?: [];
        $bytes += array_sum(array_map(filesize(...), $parts));
        $encoded = $directory . '/encoded.mp4';
        foreach ([$directory . '/init-0.mp4', ...$parts] as $part) {
            file_put_contents($encoded, file_get_contents($part), FILE_APPEND);
        }
        $count = (int) $videoEntry($encoded, 'nb_read_packets', '-count_packets');
        $frames += $count;
        $log = $directory . '/vmaf.json';
        $run([
            'ffmpeg', '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error',
            '-i', $encoded,
            '-ss', (string) ($startSegment * SEGMENT_SECONDS), '-i', $path,
            '-filter_complex', implode(';', [
                "[0:v:0]{$compared}[encoded]",
                "[1:V:0]{$steady},trim=end_frame={$count},{$compared}[source]",
                "[encoded][source]libvmaf=model=version=vmaf_v1.0.16_3d0h:n_threads=4:n_subsample=5:shortest=1:log_fmt=json:log_path={$log}",
            ]),
            '-f', 'null', '-',
        ]);
        foreach (json_decode((string) file_get_contents($log), true, flags: JSON_THROW_ON_ERROR)['frames'] as $frame) {
            $scores[] = (float) $frame['metrics']['vmaf'];
        }
        $files->remove($directory);
    }
    $played = $frames / $probe->framerate;
    $line = json_encode([
        ...$scanned,
        'factor' => $factor,
        'mean' => round(array_sum($scores) / count($scores), 2),
        'bitrate' => (int) round($bytes * 8 / $played),
        'speed' => round($played / $encodeSeconds, 2),
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
    file_put_contents($options['results'], $line, FILE_APPEND | LOCK_EX);
    echo $line;
}
