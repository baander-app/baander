<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Domain\Service;

use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use PHPUnit\Framework\TestCase;

final class VideoProcessingRulesTest extends TestCase
{
    //
    // codecFlags()
    //

    public function testCodecFlagsForLibx265IncludesGopAlignment(): void
    {
        $flags = VideoProcessingRules::codecFlags('libx265');

        $this->assertStringContainsString('-c:v libx265', $flags);
        $this->assertStringContainsString('-tag:v hvc1', $flags);
        $this->assertStringContainsString('-pix_fmt yuv420p', $flags);
        $this->assertStringContainsString('-g 180', $flags);
        $this->assertStringContainsString('-keyint_min 180', $flags);
        $this->assertStringContainsString('no-scenecut=1', $flags);
        $this->assertStringContainsString('keyint=180', $flags);
        $this->assertStringContainsString('min-keyint=180', $flags);
    }

    public function testCodecFlagsForLibvvencClosesGopsAndSetsMain10(): void
    {
        $flags = VideoProcessingRules::codecFlags('libvvenc');

        $this->assertStringContainsString('-c:v libvvenc', $flags);
        $this->assertStringContainsString('-tag:v vvc1', $flags);
        $this->assertStringContainsString('-pix_fmt yuv420p10le', $flags);
        $this->assertStringContainsString('POC0IDR=1', $flags);
        $this->assertStringContainsString('DecodingRefreshType=idr_no_radl', $flags);
        $this->assertStringContainsString('IntraPeriod=180', $flags);
        $this->assertStringContainsString('-g 180', $flags);
        $this->assertStringContainsString('-keyint_min 180', $flags);
    }

    public function testCodecFlagsForHevcNvencUsesMainProfile(): void
    {
        $flags = VideoProcessingRules::codecFlags('hevc_nvenc');

        $this->assertStringContainsString('-c:v hevc_nvenc', $flags);
        $this->assertStringContainsString('-tag:v hvc1', $flags);
        $this->assertStringContainsString('-profile:v main', $flags);
        $this->assertStringContainsString('-preset p4', $flags);
        $this->assertStringContainsString('-g 180', $flags);
        $this->assertStringContainsString('-keyint_min 180', $flags);
        // main10 profile with yuv420p is incorrect; verify main is used
        $this->assertStringNotContainsString('main10', $flags);
    }

    public function testCodecFlagsForH264Nvenc(): void
    {
        $flags = VideoProcessingRules::codecFlags('h264_nvenc');

        $this->assertStringContainsString('-c:v h264_nvenc', $flags);
        $this->assertStringContainsString('-tag:v avc1', $flags);
        $this->assertStringContainsString('-profile:v high', $flags);
        $this->assertStringContainsString('-g 180', $flags);
    }

    public function testCodecFlagsForLibsvtav1(): void
    {
        $flags = VideoProcessingRules::codecFlags('libsvtav1');

        $this->assertStringContainsString('-c:v libsvtav1', $flags);
        $this->assertStringContainsString('-preset 6', $flags);
        $this->assertStringContainsString('-g 180', $flags);
        $this->assertStringContainsString('keyint=180', $flags);
    }

    public function testCodecFlagsDefaultFallsBackToLibx265(): void
    {
        $flags = VideoProcessingRules::codecFlags('unknown_encoder');

        $this->assertStringContainsString('-c:v libx265', $flags);
        $this->assertStringContainsString('-g 180', $flags);
    }

    public function testAllEncodersHaveGopAndKeyintMin(): void
    {
        $encoders = ['libx265', 'hevc_nvenc', 'h264_nvenc', 'libsvtav1', 'libvvenc'];

        foreach ($encoders as $encoder) {
            $flags = VideoProcessingRules::codecFlags($encoder);
            $this->assertStringContainsString('-g 180', $flags, "Encoder {$encoder} should have GOP alignment");
            $this->assertStringContainsString('-keyint_min 180', $flags, "Encoder {$encoder} should have keyint_min");
        }
    }

    //
    // New hardware encoder entries
    //

    public function testCodecFlagsForHevcVaapiIncludesGopAlignment(): void
    {
        $flags = VideoProcessingRules::codecFlags('hevc_vaapi');
        $this->assertStringContainsString('-c:v hevc_vaapi', $flags);
        $this->assertStringContainsString('-g 180', $flags);
        $this->assertStringContainsString('-tag:v hvc1', $flags);
        $this->assertStringNotContainsString('-pix_fmt', $flags);
    }

    public function testCodecFlagsForH264Vaapi(): void
    {
        $flags = VideoProcessingRules::codecFlags('h264_vaapi');
        $this->assertStringContainsString('-c:v h264_vaapi', $flags);
        $this->assertStringContainsString('-tag:v avc1', $flags);
    }

    public function testCodecFlagsForHevcVideoToolbox(): void
    {
        $flags = VideoProcessingRules::codecFlags('hevc_videotoolbox');
        $this->assertStringContainsString('-c:v hevc_videotoolbox', $flags);
        $this->assertStringNotContainsString('-preset', $flags);
    }

    public function testQsvEncodersDisableLookAheadWithTheirOwnOptions(): void
    {
        $hevc = VideoProcessingRules::codecFlags('hevc_qsv');
        $h264 = VideoProcessingRules::codecFlags('h264_qsv');

        $this->assertStringContainsString('-c:v hevc_qsv', $hevc);
        $this->assertStringContainsString('-look_ahead_depth 0', $hevc);
        $this->assertStringNotContainsString('-look_ahead ', $hevc, 'hevc_qsv has no look_ahead option');
        $this->assertStringContainsString('-c:v h264_qsv', $h264);
        $this->assertStringContainsString('-look_ahead 0', $h264);
        $this->assertStringNotContainsString('-lookahead', $hevc . $h264, 'FFmpeg declares no lookahead option');
    }

    public function testCodecFlagsForHevcAmf(): void
    {
        $flags = VideoProcessingRules::codecFlags('hevc_amf');
        $this->assertStringContainsString('-c:v hevc_amf', $flags);
        $this->assertStringContainsString('-tag:v hvc1', $flags);
    }

    public function testAllNewEncodersHaveGopAndKeyintMin(): void
    {
        foreach (['hevc_vaapi', 'h264_vaapi', 'hevc_videotoolbox', 'h264_videotoolbox',
                  'hevc_qsv', 'h264_qsv', 'hevc_amf', 'h264_amf'] as $encoder) {
            $flags = VideoProcessingRules::codecFlags($encoder);
            $this->assertStringContainsString('-g 180', $flags, "{$encoder} missing -g");
            $this->assertStringContainsString('-keyint_min 180', $flags, "{$encoder} missing -keyint_min");
        }
    }

    //
    // rateControlFlags()
    //

    public function testRateControlTakesTheTierAverageAndPeakRatesAndBuffer(): void
    {
        $tier = QualityTier::p720();

        foreach (['libx265', 'libx264', 'libvvenc', 'hevc_nvenc', 'h264_vaapi', 'hevc_qsv', 'h264_amf', 'hevc_videotoolbox'] as $encoder) {
            $this->assertSame('-b:v 2800000 -maxrate 4200000 -bufsize 5600000', VideoProcessingRules::rateControlFlags($encoder, $tier), $encoder);
        }
    }

    public function testSvtAv1EncodesVbrAtTheAverageRateWithEachGopCappedAtThePeakRate(): void
    {
        $this->assertSame('-b:v 2800000', VideoProcessingRules::rateControlFlags('libsvtav1', QualityTier::p720()));
        foreach ([...QualityTier::ladder(), QualityTier::source(720, 480)] as $tier) {
            $this->assertStringContainsString(
                sprintf('maxsection-pct=%d', intdiv(100 * $tier->maxBitrate, $tier->videoBitrate)),
                VideoProcessingRules::codecFlags('libsvtav1'),
                $tier->name,
            );
        }
    }

    //
    // encodedTier()
    //

    public function testAHardwareEncodeScalesTheTierRatesAndBufferByTheMultiplierRounded(): void
    {
        $tier = QualityTier::p360();

        self::assertEquals(
            new QualityTier('360p', 360, 640, 800_001, 1_200_001, 1_600_001, 'hvc1', 'hvc1.1.6.L93.B0'),
            VideoProcessingRules::encodedTier(EncoderProfile::fromEncoderName('hevc_nvenc'), $tier, 1.0000007),
            'each rate rounds to the nearest bit per second: 800000.56, 1200000.84 and 1600001.12',
        );
        $scaled = VideoProcessingRules::encodedTier(EncoderProfile::fromEncoderName('hevc_nvenc'), QualityTier::p1080(), 1.5);
        self::assertSame([7_500_000, 11_250_000, 15_000_000], [$scaled->videoBitrate, $scaled->maxBitrate, $scaled->bufferSize]);
    }

    public function testAnEncodeScalesTheTierRatesByTheEncodersFactorAndOnlyAHardwareOneByTheMultiplierToo(): void
    {
        $rates = static function (string $encoder, float $multiplier): array {
            $encoded = VideoProcessingRules::encodedTier(
                EncoderProfile::fromEncoderName($encoder),
                QualityTier::p1080(),
                $multiplier,
            );

            return [
                $encoded->videoBitrate,
                $encoded->maxBitrate,
                $encoded->bufferSize,
            ];
        };

        self::assertSame([5_750_000, 8_625_000, 11_500_000], $rates('libx264', 1.0));
        self::assertSame([5_750_000, 8_625_000, 11_500_000], $rates('libx264', 1.5));
        self::assertSame([8_625_000, 12_937_500, 17_250_000], $rates('h264_nvenc', 1.5));
    }

    public function testAFactorAndAMultiplierOfOneKeepTheTier(): void
    {
        $tier = QualityTier::p1080();

        self::assertSame($tier, VideoProcessingRules::encodedTier(EncoderProfile::software('libx265'), $tier, 1.5));
        self::assertSame($tier, VideoProcessingRules::encodedTier(EncoderProfile::fromEncoderName('hevc_nvenc'), $tier, 1.0));
    }

    public function testAnHevcEncodeDeclaresTheLevelOfItsFramesReferenceTier(): void
    {
        self::assertSame(QualityTier::p1080()->rfc6381Codec, VideoProcessingRules::codecRfc6381('libx265', 1080));
        self::assertSame(QualityTier::fromString('8K')->rfc6381Codec, VideoProcessingRules::codecRfc6381('hevc_nvenc', 4320));
        self::assertSame('hvc1.1.6.L189.B0', VideoProcessingRules::codecRfc6381('libx265', 5000), 'a frame between 8K and 10K takes 10K\'s level');
    }

    /** Above the ladder the peak rate and buffer grow with the frame, as the source quality's do. */
    public function testAnHevcEncodeAboveTheLadderDeclaresTheLevelTheSourceQualityDeclares(): void
    {
        self::assertSame('hvc1.1.6.L210.B0', VideoProcessingRules::codecRfc6381('libx265', 6912), 'the 12K frame keeps the 12K tier\'s level 7');
        self::assertSame('hvc1.1.6.L213.B0', VideoProcessingRules::codecRfc6381('libx265', 8640), '15360x8640 buffers past level 7\'s 240 Mbit');
        self::assertSame('hvc1.1.6.H255.B0', VideoProcessingRules::codecRfc6381('hevc_nvenc', 8958), '15926x8958 is larger than every level\'s picture');
        foreach ([360, 1080, 2304, 5000, 6912, 7200, 8640, 8956, 8958] as $height) {
            self::assertSame(
                QualityTier::source(intdiv($height * 16 + 8, 9), $height)->rfc6381Codec,
                VideoProcessingRules::codecRfc6381('libx265', $height),
                sprintf('height %d', $height),
            );
        }
    }

    public function testAnAv1EncodeDeclaresTheLowestLevelThatHoldsItsReferenceTierAtThirtyFramesAndItsPeakRate(): void
    {
        $declared = [];
        foreach (QualityTier::ladder() as $tier) {
            $declared[$tier->name] = VideoProcessingRules::codecRfc6381('libsvtav1', $tier->height);
        }

        self::assertSame([
            '360p' => 'av01.0.01M.08',
            '480p' => 'av01.0.04M.08',
            '720p' => 'av01.0.05M.08',
            '1080p' => 'av01.0.08M.08',
            '1440p' => 'av01.0.12M.08',
            // 4K's 30 Mbps peak rate is level 5.0's Main tier limit.
            '4K' => 'av01.0.12M.08',
            '6K' => 'av01.0.16M.08',
            // The frame fits level 6.0, but its 84 Mbps peak rate needs 6.1's Main tier.
            '8K' => 'av01.0.17M.08',
            // Larger than every defined level's frame: the unconstrained level.
            '10K' => 'av01.0.31M.08',
            '12K' => 'av01.0.31M.08',
        ], $declared);
        self::assertSame('av01.0.16M.08', VideoProcessingRules::codecRfc6381('libsvtav1', 2304), 'a 4096x2304 source is larger than level 5\'s frame and takes 6K\'s level');
    }

    public function testAVvcEncodeDeclaresTheLowestMainTierLevelThatHoldsItsFrameRateAndRate(): void
    {
        self::assertSame('vvc1.1.L35.CQA', VideoProcessingRules::codecRfc6381('libvvenc', 360));
        self::assertSame('vvc1.1.L64.CQA', VideoProcessingRules::codecRfc6381('libvvenc', 1080));
        self::assertSame('vvc1.1.L83.CQA', VideoProcessingRules::codecRfc6381('libvvenc', 2160));
        self::assertSame('vvc1.1.L99.CQA', VideoProcessingRules::codecRfc6381('libvvenc', 4320));
        self::assertSame('vvc1.1.L255.CQA', VideoProcessingRules::codecRfc6381('libvvenc', 6912), 'a frame no Main 10 level holds takes the unconstrained level');
    }
}
