<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/**
 * PCG64 (128-bit LCG, XSL-RR output) seeded through NumPy's SeedSequence, with
 * Lemire's bounded integers over buffered 32-bit halves: the stream of
 * numpy.random.default_rng(seed), which wrote the committed synthetic outro
 * labels. The 128-bit state is held in eight 16-bit limbs, least significant first,
 * so every product fits a signed 64-bit integer.
 */
final class Pcg64
{
    private const int WORD = 0xFFFFFFFF;
    private const array MULTIPLIER = [0xF645, 0x9FCC, 0xDF64, 0x4385, 0x5DA4, 0x1FC6, 0xED05, 0x2360];
    private const int POOL_SIZE = 4;
    private const int INIT_A = 0x43B0D7E5;
    private const int MULT_A = 0x931E8875;
    private const int INIT_B = 0x8B51F9DD;
    private const int MULT_B = 0x58F38DED;
    private const int MIX_MULT_L = 0xCA01F9DD;
    private const int MIX_MULT_R = 0x4973F715;

    /** @var list<int> */
    private array $state;
    /** @var list<int> */
    private array $increment;
    private ?int $bufferedHalf = null;

    public function __construct(int $seed)
    {
        if ($seed < 0) {
            throw new \InvalidArgumentException('The seed must be a nonnegative integer.');
        }
        $words = self::seedWords($seed);
        // Four 64-bit words from eight little-endian 32-bit words: seed high, seed low, increment high, increment low.
        $initialState = self::limbs([$words[1], $words[0], $words[3], $words[2]]);
        $sequence = self::limbs([$words[5], $words[4], $words[7], $words[6]]);
        $this->increment = self::shiftLeftOne($sequence);
        $this->increment[0] |= 1;
        $this->state = array_fill(0, 8, 0);
        $this->step();
        $this->state = self::add($this->state, $initialState);
        $this->step();
    }

    /** Uniform integer in [$low, $high), as Generator.integers(low, high) with the default int64 dtype. */
    public function integer(int $low, int $high): int
    {
        $range = $high - 1 - $low;
        // A wider range would overflow the 64-bit product of Lemire's method.
        if ($range < 0 || $range >= 0x7FFFFFFF) {
            throw new \InvalidArgumentException('The half-open range must hold between 1 and 2^31 - 1 values.');
        }
        if ($range === 0) {
            return $low;
        }
        $exclusive = $range + 1;
        $product = $this->nextUint32() * $exclusive;
        $leftover = $product & self::WORD;
        if ($leftover < $exclusive) {
            $threshold = (self::WORD - $range) % $exclusive;
            while ($leftover < $threshold) {
                $product = $this->nextUint32() * $exclusive;
                $leftover = $product & self::WORD;
            }
        }
        return $low + ($product >> 32);
    }

    /**
     * Draws with replacement, as Generator.choice(values, count).
     *
     * @template T
     * @param non-empty-list<T> $values
     * @return list<T>
     */
    public function choices(array $values, int $count): array
    {
        $result = [];
        for ($drawn = 0; $drawn < $count; $drawn++) {
            $result[] = $values[$this->integer(0, count($values))];
        }
        return $result;
    }

    public function nextUint32(): int
    {
        if ($this->bufferedHalf !== null) {
            $half = $this->bufferedHalf;
            $this->bufferedHalf = null;
            return $half;
        }
        [$low, $high] = $this->next64();
        $this->bufferedHalf = $high;
        return $low;
    }

    /** @return array{int, int} The low and high 32-bit halves of the next 64-bit output. */
    public function next64(): array
    {
        $this->step();
        $folded = 0;
        for ($limb = 3; $limb >= 0; $limb--) {
            $folded = ($folded << 16) | ($this->state[$limb] ^ $this->state[$limb + 4]);
        }
        $rotation = $this->state[7] >> 10;
        $rotated = $rotation === 0
            ? $folded
            : (($folded >> $rotation) & (PHP_INT_MAX >> ($rotation - 1))) | ($folded << (64 - $rotation));
        return [$rotated & self::WORD, ($rotated >> 32) & self::WORD];
    }

    private function step(): void
    {
        $this->state = self::add(self::multiply($this->state, self::MULTIPLIER), $this->increment);
    }

    /** @return list<int> Eight 32-bit words of SeedSequence(seed).generate_state(8). */
    private static function seedWords(int $seed): array
    {
        $entropy = [];
        do {
            $entropy[] = $seed & self::WORD;
            $seed >>= 32;
        } while ($seed > 0);
        $hash = self::INIT_A;
        $hashmix = static function (int $value) use (&$hash): int {
            $value ^= $hash;
            $hash = self::multiply32($hash, self::MULT_A);
            $value = self::multiply32($value, $hash);
            return $value ^ ($value >> 16);
        };
        $mix = static function (int $x, int $y): int {
            $result = (self::multiply32(self::MIX_MULT_L, $x) - self::multiply32(self::MIX_MULT_R, $y)) & self::WORD;
            return $result ^ ($result >> 16);
        };
        $pool = [];
        for ($i = 0; $i < self::POOL_SIZE; $i++) {
            $pool[$i] = $hashmix($entropy[$i] ?? 0);
        }
        for ($source = 0; $source < self::POOL_SIZE; $source++) {
            for ($target = 0; $target < self::POOL_SIZE; $target++) {
                if ($source !== $target) {
                    $pool[$target] = $mix($pool[$target], $hashmix($pool[$source]));
                }
            }
        }
        for ($source = self::POOL_SIZE; $source < count($entropy); $source++) {
            for ($target = 0; $target < self::POOL_SIZE; $target++) {
                $pool[$target] = $mix($pool[$target], $hashmix($entropy[$source]));
            }
        }
        $words = [];
        $hash = self::INIT_B;
        for ($i = 0; $i < 8; $i++) {
            $value = $pool[$i % self::POOL_SIZE] ^ $hash;
            $hash = self::multiply32($hash, self::MULT_B);
            $value = self::multiply32($value, $hash);
            $words[] = $value ^ ($value >> 16);
        }
        return $words;
    }

    private static function multiply32(int $a, int $b): int
    {
        $low = ($a & 0xFFFF) * $b;
        $high = (($a >> 16) * $b) & 0xFFFF;
        return ($low + ($high << 16)) & self::WORD;
    }

    /**
     * @param list<int> $words 32-bit words, most significant first
     * @return list<int>
     */
    private static function limbs(array $words): array
    {
        $limbs = [];
        foreach (array_reverse($words) as $word) {
            $limbs[] = $word & 0xFFFF;
            $limbs[] = $word >> 16;
        }
        return $limbs;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function multiply(array $a, array $b): array
    {
        $product = array_fill(0, 8, 0);
        for ($i = 0; $i < 8; $i++) {
            for ($j = 0; $i + $j < 8; $j++) {
                $product[$i + $j] += $a[$i] * $b[$j];
            }
        }
        return self::normalize($product);
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     * @return list<int>
     */
    private static function add(array $a, array $b): array
    {
        return self::normalize(array_map(static fn(int $x, int $y): int => $x + $y, $a, $b));
    }

    /**
     * @param list<int> $limbs
     * @return list<int>
     */
    private static function shiftLeftOne(array $limbs): array
    {
        return self::normalize(array_map(static fn(int $limb): int => $limb << 1, $limbs));
    }

    /**
     * @param list<int> $limbs
     * @return list<int>
     */
    private static function normalize(array $limbs): array
    {
        $carry = 0;
        foreach ($limbs as $index => $limb) {
            $value = $limb + $carry;
            $limbs[$index] = $value & 0xFFFF;
            $carry = $value >> 16;
        }
        return $limbs;
    }
}
