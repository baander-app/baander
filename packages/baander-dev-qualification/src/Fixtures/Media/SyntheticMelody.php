<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/**
 * Original quarter-second note melodies with four harmonics and a decaying envelope,
 * rendered as mono signed 16-bit little-endian PCM at 11,025 Hz.
 *
 * The arithmetic order matches the generators that produced the committed labels, so
 * libm's sin and exp reproduce their samples bit for bit.
 */
final class SyntheticMelody
{
    public const int RATE = 11025;
    public const array NOTES = [130.81, 146.83, 164.81, 174.61, 196, 220, 246.94, 261.63, 293.66, 329.63];
    private const array HARMONICS = [1, 2, 3, 5];

    /** @param list<int|float> $notes One note frequency per quarter second. */
    public static function pcm(array $notes, int $seconds): string
    {
        if (count($notes) < $seconds * 4) {
            throw new \InvalidArgumentException('The melody needs one note per quarter second.');
        }
        $pcm = '';
        for ($second = 0; $second < $seconds; $second++) {
            $samples = [];
            for ($i = $second * self::RATE, $end = $i + self::RATE; $i < $end; $i++) {
                $t = $i / self::RATE;
                $note = $notes[(int) ($t * 4)];
                $envelope = 0.55 + 0.45 * exp(-8 * fmod($t, 0.25));
                $value = 0.0;
                foreach (self::HARMONICS as $harmonic) {
                    $value += sin(2 * M_PI * $note * $harmonic * $t) / $harmonic;
                }
                $samples[] = ((int) (6500 * $envelope * $value)) & 0xFFFF;
            }
            $pcm .= pack('v*', ...$samples);
        }
        return $pcm;
    }

    /** Reverses the sample order of 16-bit little-endian PCM. */
    public static function reversed(string $pcm): string
    {
        $mirrored = strrev($pcm);
        $result = '';
        foreach (str_split($mirrored, 65536) as $chunk) {
            // Reversing the bytes swapped each sample's byte order; read big-endian, write little-endian.
            $result .= pack('v*', ...unpack('n*', $chunk) ?: []);
        }
        return $result;
    }

    /** Replaces the samples from $second onward with $segment. */
    public static function overwrite(string $pcm, string $segment, int $second): string
    {
        $offset = $second * self::RATE * 2;
        if ($offset + strlen($segment) > strlen($pcm)) {
            throw new \InvalidArgumentException('The segment does not fit inside the track.');
        }
        return substr_replace($pcm, $segment, $offset, strlen($segment));
    }
}
