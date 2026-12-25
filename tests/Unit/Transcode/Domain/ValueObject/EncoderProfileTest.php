<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Domain\ValueObject;

use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EncoderProfileTest extends TestCase
{
    /**
     * @param list<string> $tiers
     * @param array{int, int}|null $measured
     */
    #[DataProvider('encoderFrames')]
    public function testAnEncoderTakesTheLadderTiersWithinItsFrameLimit(string $encoder, array $tiers, ?array $measured = null): void
    {
        $profile = EncoderProfile::fromEncoderName($encoder);
        if ($measured !== null) {
            $profile = $profile->withMaxFrame(...$measured);
        }
        $encodable = array_values(array_filter(QualityTier::ladder(), static fn(QualityTier $tier): bool => $profile->encodesFrame($tier->width, $tier->height)));

        self::assertSame($tiers, array_map(static fn(QualityTier $tier): string => $tier->name, $encodable));
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2?: array{int, int}}> */
    public static function encoderFrames(): iterable
    {
        $through4K = ['360p', '480p', '720p', '1080p', '1440p', '4K'];
        yield 'libx265 takes every tier' => ['libx265', [...$through4K, '6K', '8K', '10K', '12K']];
        yield 'libx264 stops at H.264 level 6.2' => ['libx264', [...$through4K, '6K', '8K']];
        yield 'NVENC HEVC measured at DCI 8K' => ['hevc_nvenc', [...$through4K, '6K', '8K'], [8192, 4320]];
        yield 'NVENC HEVC never measured keeps the common frame' => ['hevc_nvenc', $through4K];
        yield 'VAAPI measured at 8K' => ['hevc_vaapi', [...$through4K, '6K', '8K'], [7680, 4320]];
        yield 'VAAPI measured at 12K' => ['hevc_vaapi', [...$through4K, '6K', '8K', '10K', '12K'], [12288, 6912]];
        yield 'NVENC H.264 keeps the common frame' => ['h264_nvenc', $through4K];
        yield 'SVT-AV1 keeps the common frame' => ['libsvtav1', $through4K];
        yield 'libvvenc stops at VVC level 6.3' => ['libvvenc', [...$through4K, '6K', '8K', '10K']];
        yield 'VAAPI keeps the common frame' => ['hevc_vaapi', $through4K];
        yield 'Quick Sync keeps the common frame' => ['hevc_qsv', $through4K];
        yield 'AMF keeps the common frame' => ['hevc_amf', $through4K];
        yield 'VideoToolbox keeps the common frame' => ['hevc_videotoolbox', $through4K];
    }

    #[DataProvider('streamRateFactors')]
    public function testAnEncodersStreamRateFactorIsTheMeasuredOneOrTheLowestOfItsCodec(string $encoder, float $factor): void
    {
        self::assertSame($factor, EncoderProfile::fromEncoderName($encoder)->streamRateFactor());
    }

    /** @return iterable<string, array{string, float}> */
    public static function streamRateFactors(): iterable
    {
        yield 'the tiers hold the rates of libx265' => ['libx265', 1.0];
        yield 'libx264 measured' => ['libx264', 1.15];
        yield 'libsvtav1 measured' => ['libsvtav1', 1.05];
        yield 'libvvenc measured' => ['libvvenc', 0.7];
        yield 'VAAPI H.264 measured' => ['h264_vaapi', 1.55];
        yield 'VAAPI HEVC measured' => ['hevc_vaapi', 1.55];
        yield 'NVENC H.264 not measured' => ['h264_nvenc', 1.15];
        yield 'Quick Sync H.264 not measured' => ['h264_qsv', 1.15];
        yield 'AMF H.264 not measured' => ['h264_amf', 1.15];
        yield 'VideoToolbox H.264 not measured' => ['h264_videotoolbox', 1.15];
        yield 'NVENC HEVC not measured' => ['hevc_nvenc', 1.0];
        yield 'Quick Sync HEVC not measured' => ['hevc_qsv', 1.0];
        yield 'AMF HEVC not measured' => ['hevc_amf', 1.0];
        yield 'VideoToolbox HEVC not measured' => ['hevc_videotoolbox', 1.0];
    }

    public function testAWorkerThatHasNotReportedKeepsTheCommonFrame(): void
    {
        self::assertTrue(EncoderProfile::workerEncodes(null, 4096, 2160));
        self::assertFalse(EncoderProfile::workerEncodes(null, 6144, 3456));
        self::assertTrue(EncoderProfile::workerEncodes(EncoderProfile::software(), 6144, 3456));
        self::assertFalse(EncoderProfile::fromEncoderName('hevc_nvenc')->withMaxFrame(8192, 4320)->encodesFrame(8640, 3600), 'a frame wider than NVENC took');
        self::assertFalse(EncoderProfile::software('libsvtav1')->withMaxFrame(12288, 6912)->encodesFrame(6144, 3456), 'a software encoder keeps its known limit');
    }

    public function testAnUprightFrameFitsASoftwareEncodersLimitAndADevicesOnlyByItsOwnSides(): void
    {
        self::assertTrue(EncoderProfile::software('libsvtav1')->encodesFrame(2160, 3840));
        self::assertFalse(EncoderProfile::software('libsvtav1')->encodesFrame(3456, 6144));
        self::assertTrue(EncoderProfile::software('libx264')->encodesFrame(4320, 7680));
        self::assertTrue(EncoderProfile::fromEncoderName('hevc_vaapi')->encodesFrame(1080, 1920));
        self::assertFalse(EncoderProfile::fromEncoderName('hevc_vaapi')->encodesFrame(2160, 3840), 'the device was not measured at this height');
        self::assertTrue(EncoderProfile::fromEncoderName('hevc_vaapi')->withMaxFrame(8192, 4320)->encodesFrame(2160, 3840));
    }

    public function testSoftwareProfileDefaults(): void
    {
        $profile = EncoderProfile::software();
        $this->assertSame(HardwareAccelerator::None, $profile->accelerator);
        $this->assertSame('libx265', $profile->encoder);
        $this->assertFalse($profile->isHardware());
    }

    public function testSoftwareProfileWithCustomEncoder(): void
    {
        $profile = EncoderProfile::software('libx264');
        $this->assertSame('libx264', $profile->encoder);
        $this->assertFalse($profile->isHardware());
    }

    public function testFromEncoderNameHardware(): void
    {
        $profile = EncoderProfile::fromEncoderName('hevc_nvenc');
        $this->assertSame(HardwareAccelerator::Nvenc, $profile->accelerator);
        $this->assertSame('hevc_nvenc', $profile->encoder);
        $this->assertTrue($profile->isHardware());
    }

    public function testFromEncoderNameSoftware(): void
    {
        $profile = EncoderProfile::fromEncoderName('libx265');
        $this->assertSame(HardwareAccelerator::None, $profile->accelerator);
        $this->assertFalse($profile->isHardware());
    }

    public function testHwaccelInputFlagsForSoftware(): void
    {
        $profile = EncoderProfile::software();
        $this->assertSame('', $profile->hwaccelInputFlags());
    }

    public function testHwaccelInputFlagsForNvenc(): void
    {
        $profile = EncoderProfile::fromEncoderName('hevc_nvenc');
        $flags = $profile->hwaccelInputFlags();
        $this->assertStringContainsString('-hwaccel cuda', $flags);
        $this->assertStringContainsString('-hwaccel_output_format cuda', $flags);
    }

    public function testHwaccelInputFlagsForVaapi(): void
    {
        $profile = EncoderProfile::fromEncoderName('hevc_vaapi', '/dev/dri/renderD128');
        $flags = $profile->hwaccelInputFlags();
        $this->assertStringContainsString('-hwaccel vaapi', $flags);
        $this->assertStringContainsString("-hwaccel_device '/dev/dri/renderD128'", $flags);
        $this->assertStringContainsString('-hwaccel_output_format vaapi', $flags);
    }

    public function testDecoderFlagsEmptyByDefault(): void
    {
        $profile = EncoderProfile::fromEncoderName('hevc_nvenc');
        $this->assertSame('', $profile->decoderFlags());
    }

    public function testWithDecoderForSource(): void
    {
        $profile = EncoderProfile::fromEncoderName('hevc_nvenc');
        $resolved = $profile->withDecoderForSource('h264');
        $this->assertSame('h264_cuvid', $resolved->decoder);
        $this->assertSame('-c:v h264_cuvid', $resolved->decoderFlags());
        // Original unchanged (immutable)
        $this->assertSame('', $profile->decoder);
    }

    public function testWithDecoderForSourceReturnsSameInstanceIfNoDecoder(): void
    {
        $profile = EncoderProfile::software();
        $resolved = $profile->withDecoderForSource('h264');
        $this->assertSame($profile->encoder, $resolved->encoder);
        $this->assertSame('', $resolved->decoder);
    }

    public function testJsonSerializeRoundTrip(): void
    {
        $original = EncoderProfile::fromEncoderName('hevc_vaapi', '/dev/dri/renderD128');
        $data = $original->jsonSerialize();
        $restored = EncoderProfile::fromArray($data);

        $this->assertSame($original->accelerator, $restored->accelerator);
        $this->assertSame($original->encoder, $restored->encoder);
        $this->assertSame($original->hwaccelDevice, $restored->hwaccelDevice);
    }

    public function testEquals(): void
    {
        $a = EncoderProfile::fromEncoderName('hevc_nvenc');
        $b = EncoderProfile::fromEncoderName('hevc_nvenc');
        $this->assertTrue($a->equals($b));

        $c = EncoderProfile::fromEncoderName('hevc_vaapi');
        $this->assertFalse($a->equals($c));
    }
}
