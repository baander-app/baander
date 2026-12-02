<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class FFprobeAdapterDiscTitleTest extends TestCase
{
    private string $root;
    /** @var list<list<string>> */
    private array $submitted = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-disc-probe-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/Heat (1995)/VIDEO_TS', 0700, true);
        file_put_contents($this->root . '/heat.iso', 'image');
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        new Filesystem()->remove($this->root);
    }

    public function testADvdTitleIsProbedThroughItsTitleInputWithTheVideoProbeEntries(): void
    {
        $folder = $this->root . '/Heat (1995)/VIDEO_TS';
        $title = new DiscTitle(DiscFormat::Dvd, 3);
        $this->respond(0, $this->dvdProbe());

        $probe = new FFprobeAdapter(new JsonEncoder())->probeDiscTitle($folder, $title);

        self::assertSame(
            [[NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', $folder, '--', ...FFprobeArguments::video(VideoSourceInput::disc($folder, $title))]],
            $this->submitted,
        );
        self::assertSame(
            ['-f', 'dvdvideo', '-title', '3', '-i', $folder],
            array_slice($this->submitted[0], -6),
        );
        self::assertSame('dvdvideo', $probe->containerFormat);
        self::assertSame(0, $probe->videoStreamIndex);
        self::assertSame([720, 480], [$probe->width, $probe->height]);
        self::assertSame(5400.0, $probe->duration);
        self::assertTrue($probe->isInterlaced);
    }

    public function testATransportStreamUnderAnImageNameIsNotCheckedAgainstTheContainerTable(): void
    {
        $image = $this->root . '/heat.iso';
        $this->respond(0, [
            'format' => ['format_name' => 'mpegts', 'duration' => '7260.5', 'start_time' => '11.5'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1920, 'height' => 1080],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000'],
            ],
        ]);

        $probe = new FFprobeAdapter(new JsonEncoder())->probeDiscTitle($image, new DiscTitle(DiscFormat::Bluray, 800));

        self::assertSame(
            ['-protocol_whitelist', 'file,bluray', '-playlist', '800', '-i', 'bluray:' . $image],
            array_slice($this->submitted[0], -6),
        );
        self::assertSame('mpegts', $probe->containerFormat);
        self::assertSame('h264', $probe->videoCodec);
    }

    public function testATitleWithoutAVideoStreamIsRefused(): void
    {
        $this->respond(0, [
            'format' => ['format_name' => 'dvdvideo', 'duration' => '30.0'],
            'streams' => [['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'ac3', 'channels' => 2]],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dvd:title:2 has no video stream');
        new FFprobeAdapter(new JsonEncoder())->probeDiscTitle($this->root . '/heat.iso', new DiscTitle(DiscFormat::Dvd, 2));
    }

    public function testATitleFFprobeCannotOpenIsRefusedWithItsErrorText(): void
    {
        $this->respond(1, [], '[dvdvideo @ 0x5581] Title 9 not found');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Title 9 not found');
        new FFprobeAdapter(new JsonEncoder())->probeDiscTitle($this->root . '/heat.iso', new DiscTitle(DiscFormat::Dvd, 9));
    }

    /** @param array<string, mixed> $output */
    private function respond(int $exitCode, array $output, string $error = ''): void
    {
        $client = $this->createStub(NativeExecutionClientInterface::class);
        $client->method('submit')->willReturnCallback(function (array $argv): NativeExecutionHandle {
            $this->submitted[] = $argv;
            return new NativeExecutionHandle(str_repeat('d', 64), 1);
        });
        $client->method('inspect')->willReturn([
            'state' => 'exited',
            'exitCode' => $exitCode,
            'stdout' => $output === [] ? '' : json_encode($output, JSON_THROW_ON_ERROR),
            'stderr' => $error,
            'error' => null,
            'cpuSeconds' => 0.0,
        ]);
        $client->method('release')->willReturn(true);
        ProcessExecutor::configureNativeExecution($client);
    }

    /** @return array<string, mixed> */
    private function dvdProbe(): array
    {
        return [
            'format' => ['format_name' => 'dvdvideo', 'duration' => '5400.000000', 'start_time' => '0.000000'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'mpeg2video', 'width' => 720, 'height' => 480,
                    'avg_frame_rate' => '30000/1001', 'r_frame_rate' => '30000/1001', 'pix_fmt' => 'yuv420p', 'field_order' => 'tt'],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'ac3', 'channels' => 6, 'sample_rate' => '48000'],
                ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle'],
            ],
            'chapters' => [['start_time' => '0.000000', 'end_time' => '600.000000', 'tags' => ['title' => 'Chapter 1']]],
        ];
    }
}
