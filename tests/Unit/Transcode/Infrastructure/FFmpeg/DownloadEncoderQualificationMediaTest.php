<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadEncoderQualification;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Qualifies download encoders with the image's FFmpeg: real chunk encodes, their join, its headers and its
 * decode; and libplacebo on the Vulkan devices, against the image's Dolby Vision known-answer clips.
 */
final class DownloadEncoderQualificationMediaTest extends TestCase
{
    private const array EVERY_MODE = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

    private string $directory;

    private WarningLog $log;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-download-qualification-' . bin2hex(random_bytes(6));
        $this->log = new WarningLog();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testAWorkerWithoutHardwareQualifiesTheSoftwareEncodersAtTheirBitDepthsInEveryRateMode(): void
    {
        $result = $this->qualification()->qualify();

        self::assertNotNull($result);
        self::assertSame(hash_file('xxh128', '/usr/bin/ffmpeg'), $result->ffmpegBuild);
        self::assertSame([
            'libx264' => [8 => self::EVERY_MODE],
            'libx265' => [8 => self::EVERY_MODE, 10 => self::EVERY_MODE],
            'libsvtav1' => [8 => self::EVERY_MODE, 10 => self::EVERY_MODE],
            'libvvenc' => [10 => ['quality' => 'qp', 'bitrate' => 'vbr', 'size' => 'vbr']],
        ], self::controls($result));
        foreach ($result->encoders as $encoder) {
            self::assertSame(HardwareAccelerator::None, $encoder->accelerator);
            self::assertSame('', $encoder->device);
        }
        self::assertCount(1, $result->libplacebo, 'A worker without hardware has lavapipe only.');
        $lavapipe = $result->libplacebo[0];
        self::assertSame(['lavapipe', ''], [$lavapipe->driver, $lavapipe->vaapiDevice]);
        self::assertStringStartsWith('llvmpipe', $lavapipe->name);
        self::assertSame(['libx264' => [8], 'libx265' => [8, 10], 'libsvtav1' => [8, 10], 'libvvenc' => [10]], $lavapipe->encoders);
        self::assertSame($lavapipe, $result->libplaceboDevice());
        self::assertSame([], $this->log->warnings);
        self::assertSame([], glob($this->directory . '/*', GLOB_ONLYDIR) ?: [], 'every check removes its files');
    }

    public function testARateModeWhoseChunksCarryDifferentGlobalHeadersIsLeftOut(): void
    {
        // With `info` on, libx265 writes its options, each chunk's own rate among them, into its global header.
        $withInfo = static fn (array $command): array => array_map(
            static fn (string $argument): string => str_replace(':info=0', '', $argument),
            $command,
        );

        $result = $this->qualification(only: ['libx265'], rewrite: $withInfo)->qualify();

        self::assertNotNull($result);
        self::assertSame(['libx265' => [8 => ['quality' => 'crf'], 10 => ['quality' => 'crf']]], self::controls($result));
        self::assertSame(['libx265 vbr 8', 'libx265 vbr 10'], $this->failedChecks('different global headers'));
    }

    public function testAnEncoderWhoseJoinedFileDoesNotDecodeToItsSourceIsLeftOut(): void
    {
        $negated = static function (array $command): array {
            if (in_array('libx264', $command, true)) {
                array_splice($command, (int) array_search('-c:v', $command, true), 0, ['-vf', 'negate']);
            }

            return $command;
        };

        $result = $this->qualification(only: ['libx264'], rewrite: $negated)->qualify();

        self::assertNotNull($result);
        self::assertSame([], $result->encoders);
        self::assertSame(['libx264 crf 8', 'libx264 vbr 8'], $this->failedChecks('does not match its source'));
    }

    public function testAQualityControlThatEncodesEveryValueAlikeIsLeftOut(): void
    {
        $ignoresTheValue = static function (array $command): array {
            $value = array_search('-crf', $command, true);

            return $value === false ? $command : array_replace($command, [$value + 1 => '23']);
        };

        $result = $this->qualification(only: ['libx264'], rewrite: $ignoresTheValue)->qualify();

        self::assertNotNull($result);
        self::assertSame(['libx264' => [8 => ['bitrate' => 'vbr', 'size' => 'vbr']]], self::controls($result));
        self::assertSame(['libx264 crf 8'], $this->failedChecks('does not follow its quality value'));
    }

    public function testAVulkanDeviceWhoseReshapeMissesTheKnownAnswerIsNotRecorded(): void
    {
        // Without the RPU the profile 5 clip shows IPT as YCbCr, about 20 dB from its reference.
        $ignoresTheRpu = static fn (array $command): array => array_map(
            static fn (string $argument): string => str_replace('apply_dolbyvision=1', 'apply_dolbyvision=0', $argument),
            $command,
        );

        $result = $this->qualification(only: ['libx264'], rewrite: $ignoresTheRpu)->qualify();

        self::assertNotNull($result);
        self::assertSame([], $result->libplacebo);
        self::assertNull($result->libplaceboDevice());
        $knownAnswerMisses = array_filter($this->log->warnings, static fn (array $warning): bool => str_contains((string) ($warning['reason'] ?? ''), 'known answer'));
        self::assertSame(['llvmpipe'], array_column($knownAnswerMisses, 'device'));
    }

    public function testWithoutTheDolbyVisionClipsNoVulkanDeviceIsRecorded(): void
    {
        $result = $this->qualification(only: ['libx264'], clips: $this->directory . '/no-clips')->qualify();

        self::assertNotNull($result);
        self::assertCount(1, $result->encoders);
        self::assertSame([], $result->libplacebo);
        self::assertSame([$this->directory . '/no-clips'], array_column($this->log->warnings, 'directory'));
    }

    public function testTheConfiguredHardwareFamilysEncodersAreCheckedOnItsDeviceAndLeftOutWhenTheyFail(): void
    {
        $qualification = $this->qualification(new HardwareEncoder('vaapi', '/dev/dri/renderD200'), only: ['h264_vaapi', 'hevc_vaapi', 'av1_vaapi']);

        $result = $qualification->qualify();

        self::assertNotNull($result);
        self::assertSame([], $result->encoders);
        self::assertSame([], $result->libplacebo, 'No device feeds an encoder that did not qualify, and the GPU check fails without the node.');
        $gpuChecks = array_filter($qualification->commands, static fn (array $command): bool => in_array('vulkan=pl@va', $command, true));
        self::assertNotSame([], $gpuChecks);
        foreach ($gpuChecks as $command) {
            self::assertContains('vaapi=va:/dev/dri/renderD200', $command, 'The Vulkan device is derived from the worker\'s VAAPI device.');
        }
        $controls = ['ICQ', 'QVBR', 'CQP', 'VBR'];
        $tried = static fn (string $encoder): array => array_map(static fn (string $control): string => $encoder . ' ' . $control, $controls);
        self::assertSame([...$tried('h264_vaapi'), ...$tried('hevc_vaapi'), ...$tried('hevc_vaapi'), ...$tried('av1_vaapi'), ...$tried('av1_vaapi')], self::vaapiChecks($qualification));
        $encoders = [];
        foreach ($qualification->commands as $command) {
            $encoder = array_search('-c:v', $command, true);
            if ($encoder !== false && !in_array($command[$encoder + 1], $encoders, true)) {
                $encoders[] = $command[$encoder + 1];
            }
        }
        self::assertSame(['h264_vaapi', 'hevc_vaapi', 'av1_vaapi', 'libx264', 'libx265', 'libsvtav1', 'libvvenc'], $encoders, 'Hardware encoders come before the software encoders they replace.');
    }

    public function testOnMesasAmdDriverTheQualityModeIsConstantQp(): void
    {
        $qualification = $this->qualification(new HardwareEncoder('vaapi', '/dev/dri/renderD200'), only: ['h264_vaapi'], rewrite: self::driver('Mesa Gallium driver 25.0.7-2 for AMD Radeon Graphics (radeonsi, gfx1201, ACO, DRM 3.64, 7.3.9).'));

        $qualification->qualify();

        self::assertSame(['h264_vaapi CQP', 'h264_vaapi VBR'], self::vaapiChecks($qualification, ['h264_vaapi']));
    }

    public function testAStartWithTheSameBuildAndChecksReadsTheCachedResultAndAnotherConfigurationDoesNot(): void
    {
        $first = $this->qualification(only: ['libx264'])->qualify();
        $again = $this->qualification(only: ['libx264']);
        $hardware = $this->qualification(new HardwareEncoder('vaapi', '/dev/dri/renderD200'), only: []);

        self::assertNotNull($first);
        self::assertEquals($first, $again->qualify());
        self::assertSame([], $again->commands);
        $hardware->qualify();
        self::assertNotSame([], $hardware->commands);
    }

    #[DataProvider('endsWithoutAVerdict')]
    public function testACheckThatEndedWithoutAVerdictIsMadeAgainAtTheNextStart(string $script): void
    {
        $interrupted = $this->qualification(only: ['libx264'], rewrite: self::encoderRuns($script))->qualify();

        self::assertNotNull($interrupted);
        self::assertSame([], $interrupted->encoders);
        self::assertContains([], $this->log->warnings, 'The log says that the next start checks again.');
        $next = $this->qualification(only: ['libx264']);
        self::assertSame(['libx264' => [8 => self::EVERY_MODE]], self::controls($next->qualify() ?? self::fail('No result.')));
        self::assertNotSame([], $next->commands);
    }

    /** @return iterable<string, array{string}> */
    public static function endsWithoutAVerdict(): iterable
    {
        yield 'killed by a signal' => ['kill -9 $$'];
        yield 'past the execution worker\'s deadline' => ['echo "Native execution deadline exceeded." >&2; exit 137'];
        yield 'stopped, which FFmpeg answers with its own exit code' => ['exit 255'];
        yield 'on a full disk' => ['echo "Error writing trailer: No space left on device" >&2; exit 228'];
    }

    public function testAnEncodersOwnErrorIsItsCachedVerdict(): void
    {
        $broken = self::encoderRuns('echo "Error while opening encoder" >&2; exit 234');
        $first = $this->qualification(only: ['libx264'], rewrite: $broken)->qualify();
        $again = $this->qualification(only: ['libx264'], rewrite: $broken);

        self::assertNotNull($first);
        self::assertSame([], $first->encoders);
        self::assertEquals($first, $again->qualify());
        self::assertSame([], $again->commands);
    }

    public function testAnotherVersionOfTheVaapiDriverIsQualifiedAgain(): void
    {
        $device = new HardwareEncoder('vaapi', '/dev/dri/renderD200');
        $checks = [];
        foreach (['Mesa 25.0.7', 'Mesa 25.0.7', 'Mesa 26.2.8'] as $driver) {
            $qualification = $this->qualification($device, only: [], rewrite: self::driver($driver));
            $qualification->qualify();
            $checks[] = count($qualification->commands);
        }

        self::assertSame(1, $checks[1], 'The same driver reads the cached result after the driver was asked for.');
        self::assertSame($checks[0], $checks[2]);
        self::assertGreaterThan(1, $checks[2]);
    }

    /**
     * Runs the shell script in place of each command that encodes with libx264.
     *
     * @return Closure(list<string>): list<string>
     */
    private static function encoderRuns(string $script): Closure
    {
        return static fn (array $command): array => in_array('libx264', $command, true) ? ['/bin/sh', '-c', $script] : $command;
    }

    /**
     * Answers the question for the VAAPI driver as FFmpeg logs it; the test's device does not exist.
     *
     * @return Closure(list<string>): list<string>
     */
    private static function driver(string $name): Closure
    {
        return static fn (array $command): array => in_array('nullsrc=size=64x64:rate=25:duration=0.04', $command, true)
            ? ['/bin/sh', '-c', 'printf "[VAAPI @ 0x55cd3abac280] VAAPI driver: %s\n" "$1" >&2', 'sh', $name]
            : $command;
    }

    /**
     * @param list<string>|null $encoders
     * @return list<string> the encoder and rate control of each chunk encode tried on the VAAPI device
     */
    private static function vaapiChecks(RecordingQualification $qualification, ?array $encoders = null): array
    {
        $checks = [];
        foreach ($qualification->commands as $command) {
            $encoder = array_search('-c:v', $command, true);
            if ($encoder !== false && in_array('vaapi=vaapi_0:/dev/dri/renderD200', $command, true) && ($encoders === null || in_array($command[$encoder + 1], $encoders, true))) {
                $checks[] = $command[$encoder + 1] . ' ' . $command[(int) array_search('-rc_mode', $command, true) + 1];
            }
        }

        return $checks;
    }

    /**
     * @param list<string>|null $only the encoders whose chunk encodes run; the others' fail at once
     * @param Closure(list<string>): list<string>|null $rewrite changes each command before it runs
     */
    private function qualification(?HardwareEncoder $hardware = null, ?array $only = null, ?Closure $rewrite = null, string $clips = '/opt/baander/dolby-vision'): RecordingQualification
    {
        return new RecordingQualification(new DeploymentProfile(hardware: $hardware), $this->log, $this->directory, $only, $rewrite, $clips);
    }

    /** @return list<string> the encoder, rate control and bit depth of each check that failed with the reason */
    private function failedChecks(string $reason): array
    {
        $failed = array_filter($this->log->warnings, static fn (array $warning): bool => str_contains((string) ($warning['reason'] ?? ''), $reason));

        return array_values(array_map(
            static fn (array $warning): string => sprintf('%s %s %d', $warning['encoder'], $warning['control'], $warning['bitDepth']),
            $failed,
        ));
    }

    /** @return array<string, array<int, array<string, string>>> */
    private static function controls(QualifiedDownloadEncoders $result): array
    {
        $controls = [];
        foreach ($result->encoders as $encoder) {
            $controls[$encoder->encoder] = $encoder->controls;
        }

        return $controls;
    }
}

final class RecordingQualification extends DownloadEncoderQualification
{
    /** @var list<list<string>> */
    public array $commands = [];

    /**
     * @param list<string>|null $only
     * @param Closure(list<string>): list<string>|null $rewrite
     */
    public function __construct(
        DeploymentProfile $deploymentProfile,
        LoggerInterface $logger,
        string $directory,
        private readonly ?array $only,
        private readonly ?Closure $rewrite,
        string $clips,
    ) {
        parent::__construct($deploymentProfile, $logger, qualificationDirectory: $directory, dolbyVisionClips: $clips);
    }

    protected function exec(array $command): array
    {
        $this->commands[] = $command;
        $encoderOption = array_search('-c:v', $command, true);
        if ($this->only !== null && $encoderOption !== false && !in_array($command[$encoderOption + 1], $this->only, true)) {
            return ['code' => 1, 'output' => '', 'error' => 'The test leaves this encoder out.'];
        }

        return parent::exec($this->rewrite === null ? $command : ($this->rewrite)($command));
    }
}

final class WarningLog extends AbstractLogger
{
    /** @var list<array<string, mixed>> the context of each warning */
    public array $warnings = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($level === 'warning') {
            $this->warnings[] = $context;
        }
    }
}
