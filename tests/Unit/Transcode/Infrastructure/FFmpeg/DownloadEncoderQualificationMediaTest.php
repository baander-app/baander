<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\DTO\HardwareEncoder;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadEncoderQualification;
use Closure;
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
        $checks = [];
        foreach ($qualification->commands as $command) {
            if (in_array('vaapi=vaapi_0:/dev/dri/renderD200', $command, true)) {
                self::assertContains('vaapi=vaapi_0:/dev/dri/renderD200', $command);
                $checks[] = $command[(int) array_search('-c:v', $command, true) + 1] . ' ' . $command[(int) array_search('-rc_mode', $command, true) + 1];
            }
        }
        $controls = ['ICQ', 'QVBR', 'CQP', 'VBR'];
        $tried = static fn (string $encoder): array => array_map(static fn (string $control): string => $encoder . ' ' . $control, $controls);
        self::assertSame([...$tried('h264_vaapi'), ...$tried('hevc_vaapi'), ...$tried('hevc_vaapi'), ...$tried('av1_vaapi'), ...$tried('av1_vaapi')], $checks);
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
