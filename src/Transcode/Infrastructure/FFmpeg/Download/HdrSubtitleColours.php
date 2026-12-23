<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/**
 * Maps an ASS script's BT.709 colours to the BT.2020 PQ or HLG signal of the picture it is drawn on, with
 * white at the HDR reference white of ITU-R BT.2408, 203 cd/m²: PQ 58% or HLG 75%.
 *
 * FFmpeg's `subtitles` filter writes a script's colours into the picture as signal values, which in an
 * HDR picture puts white at the peak. A script without a `YCbCr Matrix` of its own takes BT.601's
 * there, so the mapped one names none, which is the picture's. Mapping the script costs nothing per
 * frame, unlike drawing on a transparent canvas and converting it.
 */
final class HdrSubtitleColours
{
    private const float REFERENCE_WHITE = 203.0;

    /** The nominal peak of the display an HLG signal is mapped for. */
    private const float HLG_PEAK = 1000.0;

    /** The display gamma BT.709 colours are decoded with, as ITU-R BT.1886 states it. */
    private const float SDR_GAMMA = 2.4;

    private const string STYLE_COLOUR = '/^(Primary|Secondary|Tertiary|Outline|Back)Colour$/i';

    /** @param bool $hlg whether the picture is HLG; otherwise it is PQ */
    public static function script(string $script, bool $hlg): string
    {
        $colours = [];
        $lines = preg_replace('/^YCbCr Matrix:.*\R/mi', '', $script)
            |> (static fn (?string $script): string => preg_replace('/^\[Script Info\]/m', "$0\nYCbCr Matrix: None", (string) $script, 1) ?? '')
            |> (static fn (string $script): array => explode("\n", $script));
        foreach ($lines as &$line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            if (strcasecmp($name, 'Format') === 0 && preg_match('/colour/i', $value) === 1) {
                $colours = explode(',', $value)
                    |> (static fn (array $columns): array => array_filter($columns, static fn (string $column): bool => preg_match(self::STYLE_COLOUR, trim($column)) === 1))
                    |> array_keys(...);
            } elseif (strcasecmp($name, 'Style') === 0) {
                $fields = explode(',', $value);
                foreach (array_intersect($colours, array_keys($fields)) as $column) {
                    $fields[$column] = self::styleColour(trim($fields[$column]), $hlg);
                }
                $line = $name . ':' . implode(',', $fields);
            } elseif (strcasecmp($name, 'Dialogue') === 0) {
                $line = preg_replace_callback('/\{[^}]*\}/', static fn (array $tags): string => self::tagColours($tags[0], $hlg), $line) ?? $line;
            }
        }

        return implode("\n", $lines);
    }

    /** A style's colour, `&HAABBGGRR` or the same number in decimal. */
    private static function styleColour(string $colour, bool $hlg): string
    {
        $value = preg_match('/^&?H([0-9a-f]+)&?$/i', $colour, $match) === 1 ? hexdec($match[1]) : (int) $colour;

        return sprintf('&H%02X%s', ($value >> 24) & 0xFF, self::mapped($value & 0xFFFFFF, $hlg));
    }

    /** An override block with the colours of its `\c` and `\1c` to `\4c` tags mapped. */
    private static function tagColours(string $tags, bool $hlg): string
    {
        return preg_replace_callback(
            '/(\\\\[1-4]?c)&?H?([0-9a-f]+)&?/i',
            static fn (array $tag): string => sprintf('%s&H%s&', $tag[1], self::mapped(hexdec($tag[2]) & 0xFFFFFF, $hlg)),
            $tags,
        ) ?? $tags;
    }

    /** @param int $colour the colour as BBGGRR */
    private static function mapped(int $colour, bool $hlg): string
    {
        [$red, $green, $blue] = array_map(
            static fn (int $channel): float => ($channel / 255) ** self::SDR_GAMMA * self::REFERENCE_WHITE,
            [$colour & 0xFF, ($colour >> 8) & 0xFF, ($colour >> 16) & 0xFF],
        );
        // ITU-R BT.2087 converts BT.709 primaries to BT.2020.
        $light = [
            0.6274 * $red + 0.3293 * $green + 0.0433 * $blue,
            0.0691 * $red + 0.9195 * $green + 0.0114 * $blue,
            0.0164 * $red + 0.0880 * $green + 0.8956 * $blue,
        ];
        $signal = $hlg ? self::hlg($light) : array_map(self::pq(...), $light);
        [$red, $green, $blue] = array_map(static fn (float $value): int => (int) round(255 * min(1.0, max(0.0, $value))), $signal);

        return sprintf('%02X%02X%02X', $blue, $green, $red);
    }

    /** The PQ signal of SMPTE ST 2084 for a light level in cd/m². */
    private static function pq(float $light): float
    {
        $power = ($light / 10_000) ** (2610 / 16384);

        return $light <= 0.0 ? 0.0 : ((3424 / 4096 + 2413 / 128 * $power) / (1 + 2392 / 128 * $power)) ** (2523 / 32);
    }

    /**
     * The HLG signal of ITU-R BT.2100 for a pixel's light on a display of HLG_PEAK: the inverse of its
     * system gamma of 1.2, then its OETF.
     *
     * @param array{float, float, float} $light
     * @return list<float>
     */
    private static function hlg(array $light): array
    {
        $luminance = (0.2627 * $light[0] + 0.6780 * $light[1] + 0.0593 * $light[2]) / self::HLG_PEAK;
        $gain = $luminance <= 0.0 ? 0.0 : $luminance ** (1 / 1.2 - 1);

        return array_map(static function (float $channel) use ($gain): float {
            $scene = $channel / self::HLG_PEAK * $gain;

            return $scene <= 1 / 12 ? sqrt(3 * $scene) : 0.17883277 * log(12 * $scene - 0.28466892) + 0.55991073;
        }, $light);
    }
}
