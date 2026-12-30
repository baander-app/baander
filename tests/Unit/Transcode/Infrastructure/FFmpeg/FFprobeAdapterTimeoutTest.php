<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Transcode\Application\Exception\MediaProbeTimeoutException;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class FFprobeAdapterTimeoutTest extends TestCase
{
    private const string WITHOUT_A_LENGTH_HEADER = '{"format":{"format_name":"mp3","start_time":"0.000000"},"streams":[{"index":0,"codec_type":"audio","codec_name":"mp3","sample_rate":"44100","duration":"9.0"}]}';

    private string $path;
    /** @var list<float> */
    private array $timeouts = [];

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/baander-probe-timeout-' . (random_bytes(6) |> bin2hex(...)) . '.mp3';
        file_put_contents($this->path, 'audio');
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        unlink($this->path);
    }

    /** It reads the whole file, as the digest of its audio does. */
    public function testCountingThePacketsMayTakeAsLongAsReadingTheFile(): void
    {
        $this->answer(self::exited(self::WITHOUT_A_LENGTH_HEADER), self::exited('{"streams":[{"nb_read_packets":"44100"}]}'));

        $probe = new FFprobeAdapter(new JsonEncoder())->probeAudio($this->path);

        self::assertSame(1152.0, $probe->length());
        self::assertSame([60.0, 900.0], $this->timeouts);
    }

    public function testAnEndByTheTimeLimitIsToldApartFromADamagedFile(): void
    {
        $this->answer(self::exited(self::WITHOUT_A_LENGTH_HEADER), ['state' => 'exited', 'exitCode' => -1, 'stdout' => '', 'stderr' => '', 'error' => 'Native execution deadline exceeded.']);

        $this->expectException(MediaProbeTimeoutException::class);
        new FFprobeAdapter(new JsonEncoder())->probeAudio($this->path);
    }

    /** @return array<string, mixed> */
    private static function exited(string $output): array
    {
        return ['state' => 'exited', 'exitCode' => 0, 'stdout' => $output, 'stderr' => ''];
    }

    /** @param array<string, mixed> ...$answers of the media worker's daemon, one for each command */
    private function answer(array ...$answers): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(function (array $command, float $timeout): NativeExecutionHandle {
            $this->timeouts[] = $timeout;

            return new NativeExecutionHandle(str_repeat('a', 64), count($this->timeouts));
        });
        $client->method('inspect')->willReturnCallback(fn (): array => $answers[count($this->timeouts) - 1]);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
    }
}
