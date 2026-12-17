<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/** A measured estimate: the predicted file size and the perceptual quality score of the samples. */
final readonly class EstimateResult
{
    /** @throws InvalidArgumentException when the size is not positive or the score negative */
    public function __construct(
        public int $estimatedBytes,
        public float $qualityScore,
    ) {
        if ($estimatedBytes <= 0 || $qualityScore < 0) {
            throw new InvalidArgumentException('An estimate predicts a positive size and a non-negative score.');
        }
    }

    /** @param array<string, mixed> $stored */
    public static function fromArray(array $stored): self
    {
        return new self((int) $stored['estimatedBytes'], (float) $stored['qualityScore']);
    }

    /** @return array{estimatedBytes: int, qualityScore: float} */
    public function toArray(): array
    {
        return ['estimatedBytes' => $this->estimatedBytes, 'qualityScore' => $this->qualityScore];
    }
}
