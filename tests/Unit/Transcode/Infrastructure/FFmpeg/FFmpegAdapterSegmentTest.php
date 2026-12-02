<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Tests\Support\FixedAacImplementationSetting;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\FFmpegAdapter;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\HLS\FMP4SegmentWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class FFmpegAdapterSegmentTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-adapter-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        (new Filesystem())->remove($this->directory);
    }

    /** @param array{string, ?string, ?string} $rateControl */
    #[DataProvider('encoders')]
    public function testASegmentEncodeTakesTheEncodersRateControl(string $encoder, array $rateControl): void
    {
        $client = new class implements NativeExecutionClientInterface {
            /** @var list<list<string>> */
            public array $submitted = [];

            public function handshake(): array
            {
                return ['ready' => true];
            }

            public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
            {
                $this->submitted[] = $argv;

                return new NativeExecutionHandle(str_repeat('a', 64), 1);
            }

            public function inspect(NativeExecutionHandle $handle): array
            {
                return ['state' => 'exited', 'exitCode' => 0, 'stdout' => '', 'stderr' => ''];
            }

            public function signal(NativeExecutionHandle $handle, string $signal): array
            {
                return [];
            }

            public function release(NativeExecutionHandle $handle): bool
            {
                return true;
            }
        };
        ProcessExecutor::configureNativeExecution($client);
        $policy = new MediaExecutionPolicy(new DeploymentProfile());
        $adapter = new FFmpegAdapter($policy, new NullLogger(), new FFprobeAdapter(new JsonEncoder()), new FMP4SegmentWriter($policy), new JsonEncoder(),
            new FixedAacImplementationSetting(), encoderProfile: EncoderProfile::software($encoder));

        $adapter->encodeSegment('/absent/source.mkv', 0, 6, QualityTier::p720(), [], '', '', $this->directory . '/segment.mp4');

        $encode = $client->submitted[array_key_last($client->submitted)];
        self::assertSame($encoder, self::option($encode, '-c:v'));
        self::assertSame($rateControl, [self::option($encode, '-b:v'), self::option($encode, '-maxrate'), self::option($encode, '-bufsize')]);
    }

    /** @param list<string> $argv */
    private static function option(array $argv, string $name): ?string
    {
        $index = array_search($name, $argv, true);

        return $index === false ? null : $argv[$index + 1];
    }

    /** @return iterable<string, array{string, array{string, ?string, ?string}}> */
    public static function encoders(): iterable
    {
        yield 'libx265' => ['libx265', ['2800000', '4200000', '5600000']];
        yield 'libsvtav1 at the average rate alone' => ['libsvtav1', ['2800000', null, null]];
    }
}
