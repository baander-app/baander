<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Encodes a few frames of a tier with libsvtav1 and the application's flags, and compares the level
 * the stream's sequence header carries, which the DASH muxer writes into the manifest's codec string,
 * with the level the tier declares.
 */
final class Av1CodecLevelMediaTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-av1-level-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[DataProvider('tiers')]
    public function testTheStreamCarriesTheLevelItsTierDeclares(string $name): void
    {
        $tier = QualityTier::fromString($name);
        $manifest = $this->directory . '/manifest.mpd';
        $this->media([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', sprintf('testsrc2=s=%dx%d:r=30', $tier->width, $tier->height), '-frames:v', '6',
            ...FFmpegArguments::flags(VideoProcessingRules::codecFlags('libsvtav1')),
            ...FFmpegArguments::flags(VideoProcessingRules::rateControlFlags('libsvtav1', $tier)),
            '-f', 'dash', '-seg_duration', '6', '-dash_segment_type', 'mp4', $manifest,
        ]);
        $declared = VideoProcessingRules::codecRfc6381('libsvtav1', $tier->height);

        self::assertStringContainsString(sprintf('codecs="%s"', $declared), (string) file_get_contents($manifest));
        $level = $this->media(['/usr/bin/ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=level', '-of', 'csv=p=0', $manifest]);
        self::assertSame(substr($declared, 7, 2), sprintf('%02d', (int) trim($level)));
    }

    /** @return iterable<string, array{string}> */
    public static function tiers(): iterable
    {
        foreach (['360p', '1080p'] as $name) {
            yield $name => [$name];
        }
    }

    /** @param list<string> $arguments */
    private function media(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());

        return $process->getOutput();
    }
}
