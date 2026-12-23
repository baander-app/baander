<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

/**
 * Writes a raw H.264 stream of 64x64 pictures at 25 fps, each coded as two fields in packets of their own,
 * as 1080i discs and broadcasts are. No encoder of the image codes fields. Every macroblock is I_PCM, the
 * frames differ in their luma, and every 25th is an IDR picture.
 */
final class FieldCodedH264
{
    private const int GROUP = 25;

    private string $bits = '';

    /** @param int $framePictureEvery codes every n-th picture as one frame instead of two fields; zero codes none so */
    public static function stream(int $frames, int $framePictureEvery = 0): string
    {
        $stream = '';
        for ($frame = 0; $frame < $frames; $frame++) {
            $stream .= $frame % self::GROUP === 0 ? self::parameterSets() : '';
            $stream .= $framePictureEvery > 0 && $frame % $framePictureEvery === 0
                ? self::picture($frame, null)
                : self::picture($frame, 0) . self::picture($frame, 1);
        }

        return $stream;
    }

    private static function parameterSets(): string
    {
        // Main profile, level 3.0, frame numbers and picture order counts of eight bits, one reference frame,
        // 4x2 macroblock pairs, field pictures allowed, and 50 field ticks per second in the VUI.
        $sequence = new self()->u(8, 77)->u(8, 0)->u(8, 30)->ue(0)->ue(4)->ue(0)->ue(4)->ue(1)->u(1, 0)
            ->ue(3)->ue(1)->u(1, 0)->u(1, 0)->u(1, 1)->u(1, 0)
            ->u(1, 1)->u(4, 0)->u(1, 1)->u(32, 1)->u(32, 50)->u(1, 1)->u(4, 0);
        // CAVLC, one slice group, no weighted prediction and no picture order count in the slices' fields.
        $picture = new self()->ue(0)->ue(0)->u(2, 0)->ue(0)->ue(0)->ue(0)->u(3, 0)->ue(0)->ue(0)->ue(0)->u(3, 0);

        return self::unit(0x67, $sequence->trailed()) . self::unit(0x68, $picture->trailed());
    }

    /** @param ?int $field 0 for the top field, 1 for the bottom one, null for a frame picture */
    private static function picture(int $frame, ?int $field): string
    {
        $number = $frame % self::GROUP;
        $idr = $number === 0 && $field !== 1;
        $header = new self()->ue(0)->ue(7)->ue(0)->u(8, $number)->u(1, $field === null ? 0 : 1);
        if ($field !== null) {
            $header->u(1, $field);
        }
        if ($idr) {
            $header->ue(intdiv($frame, self::GROUP) % 2);
        }
        $header->u(8, 2 * $number + ($field ?? 0))->u($idr ? 2 : 1, 0)->ue(0);
        $samples = str_repeat(chr(16 + $frame * 5 % 200), 256) . str_repeat("\x80", 128);
        $macroblock = new self()->ue(25)->aligned() . $samples;
        $slice = $header->ue(25)->aligned() . $samples . str_repeat($macroblock, ($field === null ? 16 : 8) - 1) . "\x80";

        return self::unit($idr ? 0x65 : 0x61, $slice);
    }

    private static function unit(int $header, string $payload): string
    {
        return "\0\0\0\1" . chr($header) . preg_replace('/\0\0([\0-\3])/', "\0\0\3$1", $payload);
    }

    private function u(int $length, int $value): self
    {
        $this->bits .= str_pad(decbin($value), $length, '0', STR_PAD_LEFT);

        return $this;
    }

    private function ue(int $value): self
    {
        $code = decbin($value + 1);
        $this->bits .= str_repeat('0', strlen($code) - 1) . $code;

        return $this;
    }

    private function trailed(): string
    {
        return $this->u(1, 1)->aligned();
    }

    private function aligned(): string
    {
        $bytes = array_map(
            static fn (string $bits): string => chr((int) bindec(str_pad($bits, 8, '0'))),
            str_split($this->bits, 8),
        );

        return implode('', $bytes);
    }
}
