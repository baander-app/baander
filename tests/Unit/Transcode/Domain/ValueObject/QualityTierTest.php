<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Domain\ValueObject;

use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\QualityTier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QualityTierTest extends TestCase
{
    public function testFactoryMethodsReturnCorrectDimensionsAndBitrate(): void
    {
        $p360 = QualityTier::p360();
        $this->assertSame('360p', $p360->name);
        $this->assertSame(360, $p360->height);
        $this->assertSame(640, $p360->width);
        $this->assertSame(800_000, $p360->videoBitrate);

        $p1080 = QualityTier::p1080();
        $this->assertSame('1080p', $p1080->name);
        $this->assertSame(1080, $p1080->height);
        $this->assertSame(1920, $p1080->width);
        $this->assertSame(5_000_000, $p1080->videoBitrate);

        $p4K = QualityTier::p4K();
        $this->assertSame('4K', $p4K->name);
        $this->assertSame(2160, $p4K->height);
        $this->assertSame(3840, $p4K->width);
        $this->assertSame(20_000_000, $p4K->videoBitrate);
    }

    public function testAllTiersUseHvc1Codec(): void
    {
        foreach (QualityTier::ladder() as $tier) {
            $this->assertSame('hvc1', $tier->codec, "Tier {$tier->name} should use hvc1 codec");
            $this->assertNotEmpty($tier->rfc6381Codec, "Tier {$tier->name} should have an RFC 6381 codec string");
            $this->assertGreaterThan($tier->videoBitrate, $tier->maxBitrate, "Tier {$tier->name} maxBitrate should exceed videoBitrate");
            $this->assertGreaterThan($tier->maxBitrate, $tier->bufferSize, "Tier {$tier->name} bufferSize should exceed maxBitrate");
        }
    }

    public function testFromStringReturnsCorrectTier(): void
    {
        $this->assertEquals(QualityTier::p360(), QualityTier::fromString('360p'));
        $this->assertEquals(QualityTier::p720(), QualityTier::fromString('720p'));
        $this->assertEquals(QualityTier::p1080(), QualityTier::fromString('1080p'));
        $this->assertEquals(QualityTier::p4K(), QualityTier::fromString('4K'));
        $this->assertEquals(QualityTier::p4K(), QualityTier::fromString('2160p'));
        $this->assertSame('8K', QualityTier::fromString('8k')->name);
        $this->assertSame('8K', QualityTier::fromString('4320p')->name);
        $this->assertSame('12K', QualityTier::fromString('6912P')->name);
    }

    public function testEveryNameReadsBackItsLadderTier(): void
    {
        self::assertSame(QualityTier::NAMES, array_map(static fn(QualityTier $tier): string => $tier->name, QualityTier::ladder()));
        foreach (QualityTier::ladder() as $index => $tier) {
            $heightName = sprintf('%dp', $tier->height);
            self::assertEquals($tier, QualityTier::fromString($tier->name));
            self::assertEquals($tier, QualityTier::fromString($heightName));
            if ($index > 0) {
                self::assertGreaterThan(QualityTier::ladder()[$index - 1]->height, $tier->height, 'the ladder runs shortest frame first');
            }
        }
    }

    /** @param array{int, int, int} $bitrates */
    #[DataProvider('tiersAbove4K')]
    public function testTiersAbove4KAre16By9FramesWithTheirDeclaredHevcLevel(
        string $name,
        int $width,
        int $height,
        array $bitrates,
        string $rfc6381Codec,
        string $label,
    ): void {
        $tier = QualityTier::fromString($name);

        self::assertSame([$name, $width, $height], [$tier->name, $tier->width, $tier->height]);
        self::assertSame($width * 9, $height * 16);
        self::assertSame($bitrates, [$tier->videoBitrate, $tier->maxBitrate, $tier->bufferSize]);
        self::assertSame(['hvc1', $rfc6381Codec], [$tier->codec, $tier->rfc6381Codec]);
        self::assertSame($label, $tier->label());
    }

    /** @return iterable<string, array{string, int, int, array{int, int, int}, string, string}> */
    public static function tiersAbove4K(): iterable
    {
        yield '6K at level 6.2' => ['6K', 6144, 3456, [40_000_000, 60_000_000, 80_000_000], 'hvc1.1.6.L186.B0', '3456p / 6K'];
        yield '8K at level 6.2' => ['8K', 7680, 4320, [56_000_000, 84_000_000, 112_000_000], 'hvc1.1.6.L186.B0', '4320p / 8K'];
        yield '10K at level 6.3' => ['10K', 10240, 5760, [88_000_000, 132_000_000, 176_000_000], 'hvc1.1.6.L189.B0', '5760p / 10K'];
        yield '12K at level 7' => ['12K', 12288, 6912, [114_000_000, 171_000_000, 228_000_000], 'hvc1.1.6.L210.B0', '6912p / 12K'];
    }

    public function testTiersAbove4KScale4KsRateByThePixelCountToTheThreeQuarterPower(): void
    {
        $fourK = QualityTier::p4K();
        $above = array_filter(QualityTier::ladder(), static fn(QualityTier $tier): bool => $tier->height > $fourK->height);
        self::assertNotEmpty($above);
        foreach ($above as $tier) {
            $rate = $fourK->videoBitrate * (($tier->width * $tier->height) / ($fourK->width * $fourK->height)) ** 0.75;
            self::assertSame((int) round($rate / 2_000_000) * 2_000_000, $tier->videoBitrate, $tier->name);
        }
    }

    public function testATierNamedByItsHeightIsLabelledByIt(): void
    {
        self::assertSame('1080p', QualityTier::p1080()->label());
        self::assertSame('2160p / 4K', QualityTier::p4K()->label());
    }

    public function testFromStringWithInvalidTierThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown quality tier: "16K"');

        QualityTier::fromString('16K');
    }

    public function testEquals(): void
    {
        $this->assertTrue(QualityTier::p1080()->equals(QualityTier::p1080()));
        $this->assertFalse(QualityTier::p1080()->equals(QualityTier::p720()));
    }

    #[DataProvider('sources')]
    public function testATierFitsASourceNoShorterThanItself(string $tier, int $width, int $height, bool $fits): void
    {
        self::assertSame($fits, QualityTier::fromString($tier)->fitsSource($width, $height));
    }

    /** @return iterable<string, array{string, int, int, bool}> */
    public static function sources(): iterable
    {
        yield 'NTSC DVD frame at its own height' => ['480p', 720, 480, true];
        yield 'NTSC DVD frame below a taller tier' => ['720p', 720, 480, false];
        yield 'scope frame at a tier of its full width' => ['1080p', 1920, 800, false];
        yield 'scope frame at a shorter tier' => ['720p', 1920, 800, true];
        yield 'square frame at its own height' => ['1080p', 1080, 1080, true];
        yield 'zero width' => ['360p', 0, 480, false];
        yield 'zero height' => ['360p', 640, 0, false];
    }

    #[DataProvider('framedSources')]
    public function testATierStandsUprightForASourceThatShowsTallerThanWide(string $tier, int $width, int $height, float $sampleAspectRatio, string $frame, bool $fits): void
    {
        $framed = QualityTier::fromString($tier)->framing($width, $height, $sampleAspectRatio);

        self::assertSame($frame, sprintf('%s %dx%d', $framed->label(), $framed->width, $framed->height));
        self::assertSame($fits, $framed->fitsSource($width, $height));
        self::assertEquals($framed, QualityTier::named($framed->name, $framed->width, $framed->height), 'a job reads its frame back');
    }

    /** @return iterable<string, array{string, int, int, float, string, bool}> */
    public static function framedSources(): iterable
    {
        yield 'a phone video at its own size' => ['1080p', 1080, 1920, 1.0, '1080p 1080x1920', true];
        yield 'a phone video below a larger tier' => ['1440p', 1080, 1920, 1.0, '1440p 1440x2560', false];
        yield 'a tall phone video at a smaller tier' => ['720p', 1080, 2400, 1.0, '720p 720x1280', true];
        yield 'an upright 4K video' => ['4K', 2160, 3840, 1.0, '2160p / 4K 2160x3840', true];
        yield 'a landscape video' => ['720p', 1920, 1080, 1.0, '720p 1280x720', true];
        yield 'a square video' => ['1080p', 1080, 1080, 1.0, '1080p 1920x1080', true];
        yield 'a 16:9 broadcast stored 544 columns wide' => ['480p', 544, 576, 32 / 17, '480p 854x480', true];
        yield 'an upright video stored wider than tall' => ['480p', 720, 576, 9 / 20, '480p 480x854', true];
    }

    /** @param array{int, int, int} $bitrates */
    #[DataProvider('sourceFrames')]
    public function testTheSourceQualityKeepsTheFrameAtTheReferenceTiersBitsPerPixel(
        int $width,
        int $height,
        string $reference,
        int $encodedWidth,
        int $encodedHeight,
        array $bitrates,
        ?string $level = null,
    ): void {
        $tier = QualityTier::source($width, $height);

        self::assertSame('source', $tier->name);
        self::assertTrue($tier->isSource());
        self::assertSame([$encodedWidth, $encodedHeight], [$tier->width, $tier->height]);
        self::assertSame($bitrates, [$tier->videoBitrate, $tier->maxBitrate, $tier->bufferSize]);
        self::assertSame($reference, $tier->qualifyingTier()->name);
        self::assertSame($level ?? $tier->qualifyingTier()->rfc6381Codec, $tier->rfc6381Codec);
        self::assertEquals($tier, QualityTier::named('source', $tier->width, $tier->height), 'a job rebuilds the tier from its recorded frame');
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: string, 3: int, 4: int, 5: array{int, int, int}, 6?: string}> the
     *     declared level, when given, differs from the reference tier's
     */
    public static function sourceFrames(): iterable
    {
        yield 'NTSC DVD frame: 480p bits per pixel over 720 of its 854 columns' => [720, 480, '480p', 720, 480, [1_180_000, 1_770_000, 2_361_000]];
        yield 'full HD frame matches the 1080p tier' => [1920, 1080, '1080p', 1920, 1080, [5_000_000, 7_500_000, 10_000_000]];
        yield 'scope frame takes the next taller tier' => [1920, 800, '1080p', 1920, 800, [3_704_000, 5_556_000, 7_407_000]];
        yield 'frame below the smallest tier' => [320, 240, '360p', 320, 240, [267_000, 400_000, 533_000]];
        yield '5K frame takes the 6K tier' => [5120, 2880, '6K', 5120, 2880, [27_778_000, 41_667_000, 55_556_000]];
        yield '8K frame matches the 8K tier' => [7680, 4320, '8K', 7680, 4320, [56_000_000, 84_000_000, 112_000_000]];
        yield '12K frame matches the 12K tier' => [12288, 6912, '12K', 12288, 6912, [114_000_000, 171_000_000, 228_000_000]];
        // Level 7's Main tier buffers 240 Mbit.
        yield 'frame above 12K scales up from 12K and buffers beyond level 7' => [15360, 8640, '12K', 15360, 8640, [178_125_000, 267_188_000, 356_250_000], 'hvc1.1.6.L213.B0'];
        yield 'odd frame rounds down to even' => [721, 481, '480p', 720, 480, [1_180_000, 1_770_000, 2_361_000]];
        yield '4K frame matches the 4K tier' => [3840, 2160, '4K', 3840, 2160, [20_000_000, 30_000_000, 40_000_000]];
        yield 'DCI 4K frame stays on 4K within the common frame' => [4096, 2160, '4K', 4096, 2160, [21_333_000, 32_000_000, 42_667_000]];
        yield 'portrait full HD frame qualifies through 1080p' => [1080, 1920, '1080p', 1080, 1920, [5_000_000, 7_500_000, 10_000_000]];
        yield 'PAL DVD frame qualifies through 480p by its pixels' => [720, 576, '480p', 720, 576, [1_416_000, 2_125_000, 2_833_000]];
        yield '32:9 frame qualifies through 4K by its pixels, not 1440p by its height' => [5120, 1440, '4K', 5120, 1440, [17_778_000, 26_667_000, 35_556_000]];
        yield 'crafted 8192x360 frame qualifies through 1440p, not 360p' => [8192, 360, '1440p', 8192, 360, [8_000_000, 12_000_000, 16_000_000]];
    }

    /**
     * A tier admits frames up to the common frame's margin over 4K beyond its own pixels; a frame in
     * that margin keeps the tier's bitrates but declares the level of the tier whose frame holds it.
     */
    #[DataProvider('framesInATiersMargin')]
    public function testAFrameInsideATiersMarginDeclaresTheLevelOfTheTierThatHoldsIt(int $width, int $height, string $reference, string $level): void
    {
        $tier = QualityTier::source($width, $height);

        self::assertSame($reference, $tier->qualifyingTier()->name);
        self::assertSame(QualityTier::fromString($level)->rfc6381Codec, $tier->rfc6381Codec);
    }

    /** @return iterable<string, array{int, int, string, string}> */
    public static function framesInATiersMargin(): iterable
    {
        yield '2048x1152 at the top of 1080p\'s margin' => [2048, 1152, '1080p', '1440p'];
        yield '1360x768 inside 720p\'s margin' => [1360, 768, '720p', '1080p'];
        yield '8192x4608 inside 8K\'s margin' => [8192, 4608, '8K', '10K'];
    }

    /**
     * H.265 bounds each picture dimension by Sqrt(8 * MaxLumaPs) as well as the picture's luma
     * samples, so a frame far wider or taller than 16:9 can need a level above the one its pixels
     * fit; past every level's bound it declares level 8.5, which carries no limits.
     */
    #[DataProvider('framesBeyondALevelsDimensions')]
    public function testAFrameWiderOrTallerThanALevelAdmitsDeclaresAHigherLevel(int $width, int $height, string $level): void
    {
        self::assertSame($level, QualityTier::source($width, $height)->rfc6381Codec);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function framesBeyondALevelsDimensions(): iterable
    {
        yield '2880x320 is wider than level 3.1\'s 2804 columns' => [2880, 320, 'hvc1.1.6.L120.B0'];
        yield '2804x320 at level 3.1\'s width' => [2804, 320, 'hvc1.1.6.L93.B0'];
        yield '2806x320 past level 3.1\'s width' => [2806, 320, 'hvc1.1.6.L120.B0'];
        yield '320x2880 is taller than level 3.1\'s 2804 rows' => [320, 2880, 'hvc1.1.6.L120.B0'];
        yield '8448x360 is wider than level 5\'s 8444 columns' => [8448, 360, 'hvc1.1.6.L186.B0'];
        yield '33776x400 at level 7\'s width' => [33776, 400, 'hvc1.1.6.L210.B0'];
        yield '33778x400 is wider than every level admits' => [33778, 400, 'hvc1.1.6.H255.B0'];
    }

    /**
     * Above the ladder a frame declares the lowest level whose Main tier holds its picture at the 30
     * frames per second an encode is capped to, with its peak rate and buffer, which grow with its
     * pixels; a frame no level holds declares level 8.5.
     */
    #[DataProvider('framesAboveTheLadder')]
    public function testAFrameAboveTheLadderDeclaresTheLowestLevelThatHoldsItsPictureAndRates(int $width, int $height, string $level): void
    {
        self::assertSame($level, QualityTier::source($width, $height)->rfc6381Codec);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function framesAboveTheLadder(): iterable
    {
        yield '12K frame at the 12K tier\'s level 7' => [12288, 6912, 'hvc1.1.6.L210.B0'];
        // The 12K tier's buffer scaled by the pixels: 237.5 Mbit at 12800x6912, 253.3 Mbit at 13312x7088.
        yield '12800x6912 within level 7\'s 240 Mbit buffer' => [12800, 6912, 'hvc1.1.6.L210.B0'];
        yield '13312x7088 past level 7\'s buffer' => [13312, 7088, 'hvc1.1.6.L213.B0'];
        yield '16384x8704 fills level 7.1\'s picture' => [16384, 8704, 'hvc1.1.6.L213.B0'];
        yield '16386x8704 is larger than every level\'s picture' => [16386, 8704, 'hvc1.1.6.H255.B0'];
    }

    /**
     * A 16:9 frame stays within every level's dimension bound, so the bound never moves it off the
     * tier of its pixels, whose frame an AV1 encode's declared level is taken from.
     */
    public function testA16By9FrameKeepsTheTierOfItsPixelsSoAnAv1EncodeKeepsItsLevel(): void
    {
        $ladder = QualityTier::ladder();
        for ($height = 2; $height <= 8640; $height += 2) {
            $width = intdiv($height * 16 + 8, 9);
            $byPixels = array_find($ladder, static fn(QualityTier $tier): bool => $tier->width * $tier->height >= $width * $height)
                ?? $ladder[array_key_last($ladder)];

            self::assertSame($byPixels->name, QualityTier::holding($width, $height)->name, sprintf('%dx%d', $width, $height));
            self::assertSame(
                VideoProcessingRules::codecRfc6381('libsvtav1', $byPixels->height),
                VideoProcessingRules::codecRfc6381('libsvtav1', $height),
                sprintf('%dx%d', $width, $height),
            );
        }
    }

    public function testTheSourceQualityNeedsAFrame(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QualityTier::source(1, 1080);
    }

    public function testOnlyTheSourceQualityReadsTheRecordedFrame(): void
    {
        self::assertEquals(QualityTier::p720(), QualityTier::named('720p', 1, 1));
        self::assertFalse(QualityTier::p720()->isSource());
        self::assertEquals(QualityTier::p720(), QualityTier::p720()->qualifyingTier());
        $this->expectException(\InvalidArgumentException::class);
        QualityTier::fromString('source');
    }

    public function testJsonSerialize(): void
    {
        $tier = QualityTier::p720();
        $serialized = $tier->jsonSerialize();

        $this->assertSame('720p', $serialized['name']);
        $this->assertSame(720, $serialized['height']);
        $this->assertSame(1280, $serialized['width']);
        $this->assertArrayHasKey('rfc6381Codec', $serialized);
    }

    public function testPerTierRfc6381CodecStrings(): void
    {
        $ladder = QualityTier::ladder();
        $codecs = array_combine(QualityTier::NAMES, array_map(static fn(QualityTier $tier): string => $tier->rfc6381Codec, $ladder));

        self::assertSame(
            [
                '360p' => 'hvc1.1.6.L93.B0',
                '480p' => 'hvc1.1.6.L93.B0',
                '720p' => 'hvc1.1.6.L93.B0',
                '1080p' => 'hvc1.1.6.L120.B0',
                '1440p' => 'hvc1.1.6.L150.B0',
                '4K' => 'hvc1.1.6.L186.B0',
                '6K' => 'hvc1.1.6.L186.B0',
                '8K' => 'hvc1.1.6.L186.B0',
                '10K' => 'hvc1.1.6.L189.B0',
                '12K' => 'hvc1.1.6.L210.B0',
            ],
            $codecs,
        );
    }

    public function testRfc6381CodecLevelNeverFallsAsTheFrameGrows(): void
    {
        // The numeric level (L93 → 93), since L93 sorts after L120 as text.
        $levels = array_map(
            static fn(QualityTier $tier): int => (int) preg_replace('/.*L(\d+).*/', '$1', $tier->rfc6381Codec),
            QualityTier::ladder(),
        );
        $sorted = $levels;
        sort($sorted);

        self::assertSame($sorted, $levels);
    }
}
