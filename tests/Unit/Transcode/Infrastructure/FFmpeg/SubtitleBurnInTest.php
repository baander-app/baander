<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class SubtitleBurnInTest extends TestCase
{
    /** @return iterable<string, array{?int, ?int, int, bool}> */
    public static function sources(): iterable
    {
        foreach (['SubRip' => null, 'ASS with attached font' => -1, 'PGS' => 6, 'VobSub' => 7] as $name => $stream) {
            yield $name => [$stream, null, 0, false];
            yield $name . ' after seek' => [$stream, 1, 0, false];
            yield $name . ' delayed software fallback' => [$stream, null, 1000, true];
        }
    }

    #[DataProvider('sources')]
    public function testDecodedFramesContainOnlyTheSelectedTimedSubtitle(?int $stream, ?int $startSegment, int $offsetMs, bool $hardware): void
    {
        $root = dirname(__DIR__, 4) . '/Fixtures/Transcode/Subtitles/media';
        $output = sys_get_temp_dir() . '/subtitle-burn-' . bin2hex(random_bytes(8));
        mkdir($output);
        try {
            $encoder = new SegmentEncoder(
                new MediaExecutionPolicy(new DeploymentProfile()),
                $this->createStub(FFmpegPortInterface::class),
                $this->createStub(TranscodeStoragePortInterface::class),
                $hardware ? EncoderProfile::fromEncoderName('h264_nvenc') : EncoderProfile::software('libx264'),
            );
            $args = $encoder->buildStreamArgs(
                VideoSourceInput::file($root . '/qualification.mkv'), QualityTier::p360(), 'scale=640:360', $output,
                startSegment: $startSegment, hasAudio: false, sourceFrameRate: 24.0, sourceDuration: 8.0,
                subtitleBurnIn: new SubtitleBurnIn(match ($stream) { null => $root . '/qualification.en.srt', -1 => $root . '/qualification.en.sdh.ass', default => $root . '/qualification.mkv' }, $stream !== null && $stream >= 0, $stream === -1 ? null : $stream, $stream === -1 ? dirname($root) : null, $offsetMs),
            );
            $process = new Process($args);
            $process->setTimeout(30);
            $process->mustRun();
            $off = $this->frame($output . '/manifest.mpd', $startSegment === null ? 0.5 + $offsetMs / 1000 : 1.5);
            $on = $this->frame($output . '/manifest.mpd', $startSegment === null ? 2.0 + $offsetMs / 1000 : 0.5);
            $cleared = $this->frame($output . '/manifest.mpd', $startSegment === null ? 4.0 + $offsetMs / 1000 : 1.8);
            self::assertGreaterThan(200, $this->changedPixels($off, $on));
            self::assertLessThan(100, $this->changedPixels($off, $cleared));
        } finally {
            foreach (glob($output . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($output);
        }
    }

    private function frame(string $path, float $time): string
    {
        $process = new Process(['/usr/bin/ffmpeg', '-v', 'error', '-i', $path, '-ss', (string) $time, '-frames:v', '1', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']);
        $process->mustRun();
        $frame = $process->getOutput();
        self::assertSame(640 * 360 * 3, strlen($frame));
        return $frame;
    }

    private function changedPixels(string $a, string $b): int
    {
        $changed = 0;
        for ($i = 0, $length = strlen($a); $i < $length; $i += 3) {
            if (abs(ord($a[$i]) - ord($b[$i])) + abs(ord($a[$i + 1]) - ord($b[$i + 1])) + abs(ord($a[$i + 2]) - ord($b[$i + 2])) > 90) {
                ++$changed;
            }
        }
        return $changed;
    }
}
