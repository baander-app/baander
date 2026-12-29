<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Support;

/**
 * A sound that says what time it is: one tone names the minute, a second one the second within it. A recording of any
 * three seconds therefore tells from which place of a file of up to an hour it came.
 */
final class TimeMarks
{
    /** The sampling rate that a recording must have to be read. */
    public const int RATE = 8000;

    private const int LOWEST_MINUTE = 400;
    private const int MINUTE_STEP = 20;
    private const int LOWEST_SECOND = 2000;
    private const int SECOND_STEP = 25;
    private const int WINDOW = self::RATE / 5;
    private const float SILENCE = 0.01;

    /**
     * The sound as an FFmpeg input. Noise that changes its level every ten seconds makes an encoder of variable bit
     * rate spend its bytes unevenly, as speech and pauses do.
     */
    public static function source(int $seconds, int $rate): string
    {
        $minute = sprintf('%d+%d*floor(t/60)', self::LOWEST_MINUTE, self::MINUTE_STEP);
        $second = sprintf('%d+%d*mod(floor(t),60)', self::LOWEST_SECOND, self::SECOND_STEP);
        $noise = '0.5*pow(mod(abs(sin(floor(t/10)*12.9898)*43758.5453),1),3)*(2*random(0)-1)';

        return "aevalsrc='0.12*sin(2*PI*($minute)*t)+0.12*sin(2*PI*($second)*t)+$noise':s=$rate:d=$seconds";
    }

    /**
     * The place in the file where a recording begins, in seconds, or null when it holds no change of second.
     * Silence before the first sound does not count.
     *
     * @param string $recording one channel of 32-bit little-endian floats at RATE
     */
    public static function begin(string $recording): ?float
    {
        $samples = array_values(unpack('g*', $recording) ?: []);
        $first = array_find_key($samples, static fn (float $sample): bool => abs($sample) > self::SILENCE);
        $samples = array_slice($samples, $first ?? 0);

        $step = intdiv(self::RATE, 10);
        $seconds = [];
        for ($from = 0; $from + self::WINDOW <= count($samples); $from += $step) {
            $seconds[] = self::loudest($samples, $from, self::LOWEST_SECOND, self::SECOND_STEP);
        }
        for ($index = 3; $index + 5 < count($seconds); ++$index) {
            [$old, $new] = [$seconds[$index - 3], $seconds[$index + 3]];
            if ($new === ($old + 1) % 60 && $seconds[$index - 2] === $old && $seconds[$index + 4] === $new) {
                $change = self::change($samples, ($index - 3) * $step, ($index + 3) * $step, $old, $new);
                $minute = self::loudest($samples, $change + $step, self::LOWEST_MINUTE, self::MINUTE_STEP);

                return $minute * 60 + $new - $change / self::RATE;
            }
        }

        return null;
    }

    /**
     * The sample where the tone of one second gives way to that of the next: a window around it holds both equally.
     *
     * @param list<float> $samples
     */
    private static function change(array $samples, int $from, int $to, int $old, int $new): int
    {
        $frequency = static fn (int $second): int => self::LOWEST_SECOND + self::SECOND_STEP * $second;
        for ($start = $from; $start < $to; $start += 40) {
            if (self::power($samples, $start, $frequency($new)) >= self::power($samples, $start, $frequency($old))) {
                break;
            }
        }

        return $start + intdiv(self::WINDOW, 2);
    }

    /** @param list<float> $samples */
    private static function loudest(array $samples, int $from, int $lowest, int $step): int
    {
        $powers = array_map(static fn (int $mark): float => self::power($samples, $from, $lowest + $step * $mark), range(0, 59));

        return array_search(max($powers), $powers, true);
    }

    /**
     * Goertzel's algorithm: the power of one frequency within a window.
     *
     * @param list<float> $samples
     */
    private static function power(array $samples, int $from, int $frequency): float
    {
        $coefficient = 2 * cos(2 * M_PI * $frequency / self::RATE);
        $last = $beforeLast = 0.0;
        for ($index = $from, $end = min($from + self::WINDOW, count($samples)); $index < $end; ++$index) {
            [$beforeLast, $last] = [$last, $samples[$index] + $coefficient * $last - $beforeLast];
        }

        return $last ** 2 + $beforeLast ** 2 - $coefficient * $last * $beforeLast;
    }
}
