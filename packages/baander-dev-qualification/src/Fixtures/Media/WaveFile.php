<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

final class WaveFile
{
    /** Writes mono 16-bit PCM behind the canonical 44-byte RIFF header. */
    public static function writeMono16(string $path, int $rate, string $pcm): void
    {
        $header = 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            . 'data' . pack('V', strlen($pcm));
        $contents = $header . $pcm;
        if (file_put_contents($path, $contents) !== strlen($contents)) {
            throw new \RuntimeException('Cannot write ' . $path . '.');
        }
    }
}
