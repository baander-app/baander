<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber;
use App\Transcode\Infrastructure\FFmpeg\SoftwareEncoderUnavailable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/** Qualifies the software encoders with the image's FFmpeg: a real encode of the clip and its decode back. */
final class SoftwareEncoderQualificationMediaTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-qualification-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[DataProvider('encoders')]
    public function testTheSoftwareEncoderQualifiesByItsClipsRoundTrip(string $encoder): void
    {
        $prober = new HardwareCapabilitiesProber(new MediaExecutionPolicy(new DeploymentProfile()), new NullLogger(), '/usr/bin/ffmpeg', $encoder,
            qualificationDirectory: $this->directory);

        self::assertSame($encoder, $prober->probeForWorker()->encoder);
        self::assertSame([], glob($this->directory . '/*'), 'the clip and its directory are removed');
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        foreach (['libx265', 'libx264', 'libsvtav1', 'libvvenc'] as $encoder) {
            yield $encoder => [$encoder];
        }
    }

    public function testAnEncoderThatRefusesTheStreamsRateControlIsRefusedWithTheEncodersOwnError(): void
    {
        // The rate control libsvtav1 streams encoded with before they took the average rate alone.
        $prober = new class(new MediaExecutionPolicy(new DeploymentProfile()), new NullLogger(), '/usr/bin/ffmpeg', 'libsvtav1', qualificationDirectory: $this->directory) extends HardwareCapabilitiesProber {
            protected function exec(array $command, int $timeoutSeconds = 30): string
            {
                if (in_array('dash', $command, true)) {
                    array_splice($command, (int) array_search('-b:v', $command, true) + 2, 0, ['-maxrate', '1200000', '-bufsize', '1600000']);
                }

                return parent::exec($command, $timeoutSeconds);
            }
        };

        $this->expectException(SoftwareEncoderUnavailable::class);
        $this->expectExceptionMessage('The software encoder libsvtav1 did not qualify: Svt[error]: Max Bitrate only supported with CRF mode');
        $prober->probeForWorker();
    }
}
