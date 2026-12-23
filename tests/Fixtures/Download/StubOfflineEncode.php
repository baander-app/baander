<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\DTO\OfflineEstimate;
use App\Transcode\Application\DTO\OfflineEstimateRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\DTO\ScoreBasis;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use Closure;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A media worker's encode without FFmpeg: it covers every rate mode of the codecs it is given,
 * measures every quality level at one size, and writes a small file.
 */
final class StubOfflineEncode implements OfflineEncodeInterface
{
    public const string FILE = 'prepared download';
    public const string BUILD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    public const int MEASURED_BYTES = 612_345_678;

    private const array EVERY_MODE = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

    /** @var list<OfflineEncodeRequest> */
    public array $encoded = [];

    /** @var list<OfflineEstimateRequest> */
    public array $measured = [];

    /** Runs in the encode before anything of it; it may throw. */
    public ?Closure $duringEncode = null;

    /** Runs in the measurement before anything of it; it may throw. */
    public ?Closure $duringEstimate = null;

    /** What the monitor answered the encode once its hook ran. */
    public ?bool $proceeded = null;

    /**
     * @param list<string> $codecs
     * @param list<LibplaceboDevice> $libplacebo
     */
    public function __construct(
        private readonly array $codecs = ['h264'],
        public array $libplacebo = [],
    ) {
    }

    public function qualifiedDownloadEncoders(): QualifiedDownloadEncoders
    {
        return new QualifiedDownloadEncoders(self::BUILD, array_map(self::encoder(...), $this->codecs), $this->libplacebo);
    }

    public function sampleIdentity(string $videoCodec, bool $keepHdr, int $level): string
    {
        return sprintf('%s %s software %d', $videoCodec, self::BUILD, $level);
    }

    public function encode(OfflineEncodeRequest $request, OfflineEncodeMonitorInterface $monitor): ?int
    {
        $this->encoded[] = $request;
        if ($this->duringEncode !== null) {
            ($this->duringEncode)($request, $monitor);
        }
        $monitor->encoderChosen('libx264', self::BUILD);
        $monitor->progress(OfflineEncodeStage::Video, 50);
        $this->proceeded = $monitor->proceed();
        if (!$this->proceeded) {
            return null;
        }
        new Filesystem()->dumpFile($request->output, self::FILE);

        return strlen(self::FILE);
    }

    public function estimate(OfflineEstimateRequest $request, OfflineEncodeMonitorInterface $monitor): OfflineEstimate
    {
        $this->measured[] = $request;
        if ($this->duringEstimate !== null) {
            ($this->duringEstimate)($request, $monitor);
        }
        $monitor->progress(OfflineEncodeStage::Sampling, 50);

        return new OfflineEstimate(self::MEASURED_BYTES, 10, $request->model, 94.25, 88.5, ScoreBasis::Sdr);
    }

    private static function encoder(string $codec): DownloadEncoder
    {
        return match ($codec) {
            'h264' => new DownloadEncoder('libx264', $codec, HardwareAccelerator::None, '', [8 => self::EVERY_MODE]),
            'hevc' => new DownloadEncoder('libx265', $codec, HardwareAccelerator::None, '', [8 => self::EVERY_MODE, 10 => self::EVERY_MODE]),
            'av1' => new DownloadEncoder('libsvtav1', $codec, HardwareAccelerator::None, '', [8 => self::EVERY_MODE, 10 => self::EVERY_MODE]),
            default => throw new \InvalidArgumentException('No stand-in encoder for ' . $codec . '.'),
        };
    }
}
