<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Media;

/**
 * MT19937 seeded through init_by_array with the seed's 32-bit words, with
 * rejection-sampled bounded draws: the stream of CPython's random.Random(seed),
 * which wrote the committed synthetic intro labels. PHP's own Mt19937 engine
 * seeds through init_genrand and yields a different stream.
 */
final class MersenneTwister
{
    private const int N = 624;
    private const int M = 397;
    private const int MATRIX_A = 0x9908B0DF;
    private const int UPPER_MASK = 0x80000000;
    private const int LOWER_MASK = 0x7FFFFFFF;
    private const int WORD = 0xFFFFFFFF;

    /** @var array<int, int> */
    private array $state = [];
    private int $index;

    public function __construct(int $seed)
    {
        if ($seed < 0) {
            throw new \InvalidArgumentException('The seed must be a nonnegative integer.');
        }
        $key = [];
        do {
            $key[] = $seed & self::WORD;
            $seed >>= 32;
        } while ($seed > 0);
        $this->initialize(19650218);
        $i = 1;
        $j = 0;
        for ($k = max(self::N, count($key)); $k > 0; $k--) {
            $previous = $this->state[$i - 1];
            $this->state[$i] = (($this->state[$i] ^ ((($previous ^ ($previous >> 30)) * 1664525) & self::WORD)) + $key[$j] + $j) & self::WORD;
            $i++;
            $j++;
            if ($i >= self::N) {
                $this->state[0] = $this->state[self::N - 1];
                $i = 1;
            }
            if ($j >= count($key)) {
                $j = 0;
            }
        }
        for ($k = self::N - 1; $k > 0; $k--) {
            $previous = $this->state[$i - 1];
            $this->state[$i] = (($this->state[$i] ^ ((($previous ^ ($previous >> 30)) * 1566083941) & self::WORD)) - $i) & self::WORD;
            $i++;
            if ($i >= self::N) {
                $this->state[0] = $this->state[self::N - 1];
                $i = 1;
            }
        }
        $this->state[0] = 0x80000000;
    }

    public function nextUint32(): int
    {
        if ($this->index >= self::N) {
            $this->twist();
        }
        $y = $this->state[$this->index++];
        $y ^= $y >> 11;
        $y ^= ($y << 7) & 0x9D2C5680;
        $y ^= ($y << 15) & 0xEFC60000;
        return ($y ^ ($y >> 18)) & self::WORD;
    }

    /** Uniform integer in [0, $bound), drawn from the fewest leading bits that can hold the bound. */
    public function below(int $bound): int
    {
        if ($bound < 1 || $bound > self::WORD) {
            throw new \InvalidArgumentException('The bound must lie between 1 and 2^32 - 1.');
        }
        $bits = strlen(decbin($bound));
        do {
            $value = $this->nextUint32() >> (32 - $bits);
        } while ($value >= $bound);
        return $value;
    }

    /**
     * @template T
     * @param non-empty-list<T> $values
     * @return T
     */
    public function choice(array $values): mixed
    {
        return $values[$this->below(count($values))];
    }

    private function initialize(int $seed): void
    {
        $this->state = [0 => $seed];
        for ($i = 1; $i < self::N; $i++) {
            $previous = $this->state[$i - 1];
            $this->state[$i] = (1812433253 * ($previous ^ ($previous >> 30)) + $i) & self::WORD;
        }
        $this->index = self::N;
    }

    private function twist(): void
    {
        for ($k = 0; $k < self::N; $k++) {
            $y = ($this->state[$k] & self::UPPER_MASK) | ($this->state[($k + 1) % self::N] & self::LOWER_MASK);
            $this->state[$k] = $this->state[($k + self::M) % self::N] ^ ($y >> 1) ^ (($y & 1) === 1 ? self::MATRIX_A : 0);
        }
        $this->index = 0;
    }
}
