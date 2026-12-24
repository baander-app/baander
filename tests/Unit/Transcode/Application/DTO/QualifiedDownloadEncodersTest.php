<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use PHPUnit\Framework\TestCase;

final class QualifiedDownloadEncodersTest extends TestCase
{
    private const array EVERY_MODE = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

    public function testTheDriverIsTheOneFfmpegsLogNames(): void
    {
        self::assertSame('radeonsi', DownloadEncoder::driverOf('Mesa Gallium driver 25.0.7-2+deb13u1 for AMD Radeon Graphics (radeonsi, gfx1201, ACO, DRM 3.64, 7.3.9-1-default).'));
        self::assertSame('other', DownloadEncoder::driverOf('Intel iHD driver for Intel(R) Gen Graphics - 25.2.3 ().'));
        self::assertSame('other', DownloadEncoder::driverOf('Mesa Gallium driver 25.0.7 for D3D12 (Radeon).'));
        self::assertSame('other', DownloadEncoder::driverOf(''));
    }

    public function testDownloadsUseAHardwareEncoderOnlyWhereItWasMeasured(): void
    {
        self::assertTrue(self::vaapi('h264_vaapi', 'h264', 'radeonsi')->measured());
        self::assertTrue(self::vaapi('av1_vaapi', 'av1', 'radeonsi')->measured());
        self::assertFalse(self::vaapi('hevc_vaapi', 'hevc', 'radeonsi')->measured(), 'No measured Mesa version qualifies its HEVC encoder.');
        self::assertFalse(self::vaapi('h264_vaapi', 'h264', 'other')->measured());
        self::assertFalse(new DownloadEncoder('h264_nvenc', 'h264', HardwareAccelerator::Nvenc, '', [8 => self::EVERY_MODE], 'other')->measured());
        self::assertTrue(self::software('libx264', 'h264')->measured());
    }

    public function testTheEncodersOfAChoiceKeepTheWorkersOrderAndLeaveOutTheOthers(): void
    {
        $encoders = new QualifiedDownloadEncoders(str_repeat('a', 32), [
            self::vaapi('hevc_vaapi', 'hevc', 'radeonsi'),
            self::vaapi('av1_vaapi', 'av1', 'radeonsi'),
            self::software('libsvtav1', 'av1'),
            self::software('libx265', 'hevc'),
        ]);
        $names = static fn (string $codec, int $bitDepth, DownloadRateMode $mode, ?LibplaceboDevice $device = null): array => array_map(
            static fn (DownloadEncoder $encoder): string => $encoder->encoder,
            $encoders->covering($codec, $bitDepth, $mode, $device),
        );

        self::assertSame(['av1_vaapi', 'libsvtav1'], $names('av1', 8, DownloadRateMode::Bitrate));
        self::assertSame(['libsvtav1'], $names('av1', 8, DownloadRateMode::Quality), 'The hardware encoder has no quality mode.');
        self::assertSame(['libsvtav1'], $names('av1', 10, DownloadRateMode::Size), 'The hardware encoder has no 10 bits.');
        self::assertSame(['libsvtav1'], $names('av1', 8, DownloadRateMode::Bitrate, new LibplaceboDevice('lavapipe', 'llvmpipe', '', ['libsvtav1' => [8, 10]])));
        self::assertSame(['libx265'], $names('hevc', 8, DownloadRateMode::Bitrate), 'The hardware encoder was not measured.');
        self::assertSame([], $names('h264', 8, DownloadRateMode::Bitrate));
    }

    public function testDownloadsRunLibplaceboOnAMeasuredGpuBeforeLavapipe(): void
    {
        $lavapipe = new LibplaceboDevice('lavapipe', 'llvmpipe', '', ['libx264' => [8]]);
        $on = static fn (string $driver): ?LibplaceboDevice => new QualifiedDownloadEncoders(
            str_repeat('a', 32),
            [],
            [$lavapipe, new LibplaceboDevice($driver, 'A GPU', '/dev/dri/renderD128', ['h264_vaapi' => [8]])],
        )->libplaceboDevice();

        self::assertSame('radv', $on('radv')?->driver);
        self::assertTrue($on('radv')->convertsFrame(3840, 2160));
        self::assertSame($lavapipe, $on('other'), 'Nobody has measured the driver.');
        self::assertFalse($lavapipe->convertsFrame(3840, 2160));
    }

    private static function vaapi(string $encoder, string $codec, string $driver): DownloadEncoder
    {
        return new DownloadEncoder($encoder, $codec, HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [8 => ['bitrate' => 'vbr', 'size' => 'vbr']], $driver);
    }

    private static function software(string $encoder, string $codec): DownloadEncoder
    {
        return new DownloadEncoder($encoder, $codec, HardwareAccelerator::None, '', [8 => self::EVERY_MODE, 10 => self::EVERY_MODE]);
    }
}
