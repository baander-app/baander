#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\CodecLevel;
use App\Transcode\Infrastructure\FFmpeg\Download\CopiedAudioRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadEncoderQualification;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadSubtitles;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineDownloadEncode;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;

/*
 * Measures one title with one download encoder through the classes a download runs, and appends a
 * JSON line per value to the results file:
 *
 *   measure.php scan    <title> <encoder> <tier> <constant quality>...   sample encodes, their predicted size and VMAF
 *   measure.php quality <title> <encoder> <tier> <level>...              a level's estimate against the finished file
 *   measure.php bitrate <title> <encoder> <tier> <bits per second>...    the finished file's average rate
 *   measure.php size    <title> <encoder> <tier> <bytes>...              the finished file's size
 *   measure.php encoders                                                the qualified encoders
 *
 * Options: --results=<file> --work=<directory> --cache=<directory> --threads=<n> --model=<VmafModel case>
 * --keep-hdr --vaapi=<device node>. The tier is a quality ladder name or `source`. A line that is in the
 * results file already is not measured again.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = ['results' => '/results/results.jsonl', 'work' => '/results/work', 'cache' => '/results/qualification', 'threads' => '4', 'model' => 'Desktop'];
$arguments = [];
foreach (array_slice($_SERVER['argv'], 1) as $argument) {
    if (str_starts_with($argument, '--')) {
        [$name, $value] = [...explode('=', substr($argument, 2), 2), ''];
        $options[$name] = $value;
    } else {
        $arguments[] = $argument;
    }
}
$hardware = isset($options['vaapi']) ? new HardwareEncoder('vaapi', $options['vaapi']) : null;
$qualified = new DownloadEncoderQualification(new DeploymentProfile(hardware: $hardware), new NullLogger(), qualificationDirectory: $options['cache'])->qualify()
    ?? throw new RuntimeException('No encoder qualified.');
$command = array_shift($arguments);
if ($command === 'encoders') {
    echo json_encode($qualified, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}
[$path, $encoderName, $tier] = $arguments;
$values = array_slice($arguments, 3);
$encoder = array_find($qualified->encoders, static fn(DownloadEncoder $candidate): bool => $candidate->encoder === $encoderName)
    ?? throw new RuntimeException($encoderName . ' did not qualify.');
$only = new QualifiedDownloadEncoders($qualified->ffmpegBuild, [$encoder], $qualified->libplacebo);
$keepHdr = isset($options['keep-hdr']);
$threads = (int) $options['threads'];
$model = constant(VmafModel::class . '::' . $options['model']);
$title = basename($path);
$hash = 'calibration:' . $title . ':' . filesize($path);

$monitor = new class implements OfflineEncodeMonitorInterface {
    /** @phpstan-pure */
    public function proceed(): bool
    {
        return true;
    }

    public function encoderChosen(string $encoder, string $ffmpegBuild): void {}

    public function progress(OfflineEncodeStage $stage, int $percent): void
    {
        fprintf(STDERR, "\r%s %3d%%", $stage->value, $percent);
    }
};
$catalog = new class ($path, $hash) implements VideoPortInterface {
    private Video $video;

    public function __construct(private readonly string $path, private readonly string $hash)
    {
        $this->video = Video::create($path, $hash);
    }

    public function getSourceMetadata(PublicId $publicId, LibraryReadScope $scope): VideoSourceMetadata
    {
        return new VideoSourceMetadata(Uuid::v7(), $publicId->toString(), $this->path, basename($this->path), (int) filesize($this->path), 'video/mp4', $this->hash, null, null, null, [], null, null, null, null);
    }

    public function findByPublicId(PublicId $publicId): Video
    {
        return $this->video;
    }

    public function isVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): bool
    {
        return true;
    }

    public function findByUuid(Uuid $id): Video
    {
        return $this->video;
    }

    public function libraryIds(Uuid $id): array
    {
        return [];
    }
};
$settings = new class implements SystemSettingsPortInterface {
    public function get(string $key): string
    {
        return 'ffmpeg';
    }
};
$samples = new SampleEncoder(new SourceVideoBytes(), new DownloadCommandBuilder(), new OfflineMuxer(), new VmafScorer());
// The corpus has no subtitles and no request names one, so nothing asks the catalog for them.
$subtitles = new ReflectionClass(DownloadSubtitles::class)->newInstanceWithoutConstructor();
$downloads = new OfflineDownloadEncode($catalog, $settings, new AacImplementationProbe('/usr/bin/ffmpeg'), new ChunkPlanner(), new DownloadCommandBuilder(), new OfflineMuxer(), new HdrSideDataProbe(), $samples, $subtitles, new CopiedAudioRate());

$input = VideoSourceInput::file($path);
$probe = new FFprobeAdapter(new JsonEncoder())->probeVideo($path);
$bitDepth = DownloadEncoder::outputBitDepth($encoder->codec, $keepHdr ? 10 : 8);
$ladder = $tier === QualityTier::SOURCE ? null : QualityTier::fromString($tier);
$run = implode('|', [$title, $encoderName, $tier, $command, (int) $keepHdr, $model->name]);
$directory = sprintf('%s/%s', $options['work'], hash('xxh128', $run));
$files = new Filesystem();
$files->mkdir($directory);

$measured = [];
foreach (is_file($options['results']) ? file($options['results'], FILE_IGNORE_NEW_LINES) : [] as $line) {
    $row = json_decode($line, true);
    $measured[implode('|', array_map(static fn(string $key): string => (string) json_encode($row[$key] ?? null), ['command', 'title', 'encoder', 'tier', 'hdr', 'model', 'value']))] = true;
}
foreach ($values as $value) {
    $row = ['command' => $command, 'title' => $title, 'encoder' => $encoderName, 'tier' => $tier, 'hdr' => $keepHdr, 'model' => $model->name, 'value' => (int) $value];
    if (isset($measured[implode('|', array_map(json_encode(...), $row))])) {
        continue;
    }
    $started = hrtime(true);
    $request = static fn(DownloadRateMode $mode, string $work, string $output): OfflineEncodeRequest => new OfflineEncodeRequest(
        Uuid::v7(),
        $hash,
        (int) filesize($path),
        (int) filemtime($path),
        $tier,
        $encoder->codec,
        $mode,
        (int) $value,
        [],
        [],
        [],
        null,
        $keepHdr,
        $encoderName,
        $work,
        $output,
        $threads,
    );
    if ($command === 'scan') {
        [, $device] = OfflineDownloadEncode::encoderAndDevice($only, $encoder->codec, $bitDepth, DownloadRateMode::Quality, $encoderName, $picture ??= new HdrSideDataProbe()->probe($input), $probe, $keepHdr, $ladder);
        $video = new DownloadVideo($input, $probe, $picture, $encoder, $bitDepth, $keepHdr, $ladder, sourceStartTime: $probe->containerStartTime, libplacebo: $device);
        $cap = $encoder->controls[$bitDepth]['quality'] === 'qvbr' ? ChunkRate::averageWithin(CodecLevel::peakBitrate($encoder->codec, $video->level())) : null;
        $result = $samples->measure($video, $hash, ChunkRate::quality((float) $value, $cap), $model, $directory, $monitor, $threads, $qualified->libplaceboDevice())
            ?? throw new RuntimeException('The scan stopped.');
        $row += [
            'videoBytes' => $result->videoBytes, 'samples' => $result->samples, 'frames' => $result->frames,
            'mean' => round($result->meanScore(), 2), 'low' => round($result->lowScore(), 2),
            'bitrate' => (int) round($result->videoBytes * 8 / $result->seconds),
        ];
    } else {
        $work = $directory . '/' . $value;
        $output = $work . '.mp4';
        $mode = DownloadRateMode::from($command);
        if ($mode === DownloadRateMode::Quality) {
            $estimate = $downloads->estimate(new OfflineEstimateRequest(
                Uuid::v7(),
                $hash,
                (int) filesize($path),
                (int) filemtime($path),
                $tier,
                $encoder->codec,
                (int) $value,
                [],
                [],
                $keepHdr,
                $encoderName,
                $model,
                $work . '-samples',
                $threads,
            ), $monitor, $only) ?? throw new RuntimeException('The estimate stopped.');
            $row += ['estimate' => $estimate->estimatedBytes, 'samples' => $estimate->samples, 'mean' => $estimate->meanScore, 'low' => $estimate->lowScore, 'estimateSeconds' => round((hrtime(true) - $started) / 1e9, 1)];
        }
        try {
            $bytes = $downloads->encode($request($mode, $work, $output), $monitor, $only) ?? throw new RuntimeException('The encode stopped.');
            $duration = new FFprobeAdapter(new JsonEncoder())->probeVideo($output)->duration;
            $row += ['bytes' => $bytes, 'duration' => $duration, 'bitrate' => (int) round($bytes * 8 / $duration), 'error' => match ($mode) {
                DownloadRateMode::Quality => round($row['estimate'] / $bytes - 1, 4),
                DownloadRateMode::Bitrate => round($bytes * 8 / $duration / (int) $value - 1, 4),
                DownloadRateMode::Size => round($bytes / (int) $value - 1, 4),
            }];
        } catch (OfflineEncodeFailedException $failure) {
            $row += ['failure' => $failure->getMessage()];
        }
        $files->remove([$work, $output, $work . '-samples']);
    }
    $row['seconds'] = round((hrtime(true) - $started) / 1e9, 1);
    $row['threads'] = $threads;
    file_put_contents($options['results'], json_encode($row, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
    echo PHP_EOL, json_encode($row, JSON_THROW_ON_ERROR), PHP_EOL;
}
$files->remove($directory);
