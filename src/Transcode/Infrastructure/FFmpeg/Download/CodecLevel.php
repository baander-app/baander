<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/**
 * The lowest codec level, from a floor that every common decoder accepts, that holds a frame at a
 * frame rate and a peak rate. A download pins it in every chunk's encoder, so each chunk's global
 * header declares the same level: x264 and x265 otherwise derive it from each chunk's own rate.
 */
final class CodecLevel
{
    /**
     * H.264 levels by level_idc (Rec. ITU-T H.264, Table A-1): the macroblocks per second, the frame
     * size in macroblocks and the Main profile's peak rate in kbit/s. High profile allows 1.25 times
     * that rate (Table A-2).
     */
    private const array H264 = [
        30 => [40_500, 1_620, 10_000],
        31 => [108_000, 3_600, 14_000],
        32 => [216_000, 5_120, 20_000],
        40 => [245_760, 8_192, 20_000],
        41 => [245_760, 8_192, 50_000],
        42 => [522_240, 8_704, 50_000],
        50 => [589_824, 22_080, 135_000],
        51 => [983_040, 36_864, 240_000],
        52 => [2_073_600, 36_864, 240_000],
        60 => [4_177_920, 139_264, 240_000],
        61 => [8_355_840, 139_264, 480_000],
        62 => [16_711_680, 139_264, 800_000],
    ];

    /**
     * HEVC levels by general_level_idc (Rec. ITU-T H.265, Tables A.8 and A.9): the largest picture in
     * luma samples, the luma samples per second and the Main tier's peak rate in kbit/s, which the
     * Main and Main 10 profiles take at a factor of 1000.
     */
    private const array HEVC = [
        90 => [552_960, 16_588_800, 6_000],
        93 => [983_040, 33_177_600, 10_000],
        120 => [2_228_224, 66_846_720, 12_000],
        123 => [2_228_224, 133_693_440, 20_000],
        150 => [8_912_896, 267_386_880, 25_000],
        153 => [8_912_896, 534_773_760, 40_000],
        156 => [8_912_896, 1_069_547_520, 60_000],
        180 => [35_651_584, 1_069_547_520, 60_000],
        183 => [35_651_584, 2_139_095_040, 120_000],
        186 => [35_651_584, 4_278_190_080, 240_000],
    ];

    /**
     * AV1 levels by seq_level_idx (AV1 specification, Annex A): the largest picture in luma samples,
     * its largest width and height, the displayed luma samples per second and the Main tier's peak
     * rate in kbit/s.
     */
    private const array AV1 = [
        4 => [665_856, 4_352, 2_448, 19_975_680, 6_000],
        5 => [1_065_024, 5_504, 3_096, 31_950_720, 10_000],
        8 => [2_359_296, 6_144, 3_456, 70_778_880, 12_000],
        9 => [2_359_296, 6_144, 3_456, 141_557_760, 20_000],
        12 => [8_912_896, 8_192, 4_352, 267_386_880, 30_000],
        13 => [8_912_896, 8_192, 4_352, 534_773_760, 40_000],
        14 => [8_912_896, 8_192, 4_352, 1_069_547_520, 60_000],
        16 => [35_651_584, 16_384, 8_704, 1_069_547_520, 60_000],
        17 => [35_651_584, 16_384, 8_704, 2_139_095_040, 100_000],
        18 => [35_651_584, 16_384, 8_704, 4_278_190_080, 160_000],
    ];

    /**
     * VVC levels by general_level_idc (Rec. ITU-T H.266, Tables A.1 and A.2): the largest picture
     * in luma samples, the luma samples per second and the Main tier's peak rate in bits per second.
     */
    private const array VVC = [
        16 => [36_864, 552_960, 128_000],
        32 => [122_880, 3_686_400, 1_500_000],
        35 => [245_760, 7_372_800, 3_000_000],
        48 => [552_960, 16_588_800, 6_000_000],
        51 => [983_040, 33_177_600, 10_000_000],
        64 => [2_228_224, 66_846_720, 12_000_000],
        67 => [2_228_224, 133_693_440, 20_000_000],
        80 => [8_912_896, 267_386_880, 25_000_000],
        83 => [8_912_896, 534_773_760, 40_000_000],
        86 => [8_912_896, 1_069_547_520, 60_000_000],
        96 => [35_651_584, 1_069_547_520, 60_000_000],
        99 => [35_651_584, 2_139_095_040, 120_000_000],
        102 => [35_651_584, 4_278_190_080, 240_000_000],
        105 => [80_216_064, 4_812_963_840, 320_000_000],
    ];

    /**
     * The level as each codec's header counts it: H.264's level_idc, HEVC's general_level_idc,
     * AV1's seq_level_idx and VVC's general_level_idc.
     *
     * @param ?int $peakBitrate the highest peak rate in bits per second, or null when no rate bounds it
     */
    public static function of(string $codec, int $width, int $height, float $frameRate, ?int $peakBitrate): int
    {
        if ($width < 2 || $height < 2 || !is_finite($frameRate) || $frameRate <= 0.0) {
            throw new InvalidArgumentException('A codec level needs a frame and a frame rate.');
        }
        $kbps = $peakBitrate === null ? 0 : (int) ceil($peakBitrate / 1000);
        $samples = $width * $height;
        $holds = match ($codec) {
            'h264' => static function (array $limits) use ($width, $height, $frameRate, $kbps): bool {
                $macroblocks = intdiv($width + 15, 16) * intdiv($height + 15, 16);
                $side = sqrt(8 * $limits[1]);

                return $macroblocks <= $limits[1] && $macroblocks * $frameRate <= $limits[0]
                    && intdiv($width + 15, 16) <= $side && intdiv($height + 15, 16) <= $side
                    && $kbps <= self::peakKbps('h264', $limits);
            },
            'hevc' => static function (array $limits) use ($width, $height, $samples, $frameRate, $kbps): bool {
                $side = sqrt(8 * $limits[0]);

                return $samples <= $limits[0] && $width <= $side && $height <= $side
                    && $samples * $frameRate <= $limits[1] && $kbps <= self::peakKbps('hevc', $limits);
            },
            'av1' => static fn (array $limits): bool => $samples <= $limits[0] && $width <= $limits[1] && $height <= $limits[2]
                && $samples * $frameRate <= $limits[3] && $kbps <= self::peakKbps('av1', $limits),
            'vvc' => static fn (array $limits): bool => $samples <= $limits[0] && max($width, $height) ** 2 <= $limits[0] * 8
                && $samples * $frameRate <= $limits[1] && $kbps <= self::peakKbps('vvc', $limits),
            default => throw self::unknown($codec),
        };

        return array_find_key(self::table($codec), $holds) ?? throw new InvalidArgumentException(sprintf(
            'No %s level holds %dx%d at %.3f fps and %d kbit/s.',
            $codec,
            $width,
            $height,
            $frameRate,
            $kbps,
        ));
    }

    /** The highest peak rate any level that holds the frame at the frame rate allows, in bits per second. */
    public static function highestPeakBitrate(string $codec, int $width, int $height, float $frameRate): int
    {
        self::of($codec, $width, $height, $frameRate, null);

        // Every limit grows with the level, so the last level holds whatever a lower one holds.
        return self::peakBitrate($codec, array_key_last(self::table($codec)));
    }

    /** The highest peak rate a level allows, in bits per second: H.264's in the High profile, HEVC's, AV1's and VVC's in the Main tier. */
    public static function peakBitrate(string $codec, int $level): int
    {
        $limits = self::table($codec)[$level] ?? throw new InvalidArgumentException(sprintf('%s has no level %d.', $codec, $level));

        return (int) (self::peakKbps($codec, $limits) * 1000);
    }

    /** @return non-empty-array<int, list<int>> */
    private static function table(string $codec): array
    {
        return match ($codec) {
            'h264' => self::H264,
            'hevc' => self::HEVC,
            'av1' => self::AV1,
            'vvc' => self::VVC,
            default => throw self::unknown($codec),
        };
    }

    private static function unknown(string $codec): InvalidArgumentException
    {
        return new InvalidArgumentException('No level table for ' . $codec);
    }

    /** @param list<int> $limits a row of the codec's level table */
    private static function peakKbps(string $codec, array $limits): float
    {
        return match ($codec) {
            'h264' => $limits[2] * 1.25,
            'hevc' => (float) $limits[2],
            'vvc' => $limits[2] / 1000,
            default => (float) $limits[4],
        };
    }
}
