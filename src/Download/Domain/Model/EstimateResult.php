<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use InvalidArgumentException;

/**
 * A measured estimate of a quality-level download: the predicted file size and the perceptual
 * quality of its sample encodes, as VMAF scores of the named model, which do not compare across
 * models.
 */
final readonly class EstimateResult
{
    /**
     * @param string $model the VMAF model that scored the samples
     * @param float $meanScore the mean score of the scored frames
     * @param float $lowScore the 5th percentile of the scored frames' scores
     *
     * @throws InvalidArgumentException when the size or the sample count is not positive, or a score lies outside 0 to 100
     */
    public function __construct(
        public int $estimatedBytes,
        public int $samples,
        public string $model,
        public float $meanScore,
        public float $lowScore,
        public ScoreBasis $basis,
    ) {
        if ($estimatedBytes <= 0 || $samples <= 0 || trim($model) === '') {
            throw new InvalidArgumentException('An estimate predicts a positive size from samples a named model scored.');
        }
        foreach ([$meanScore, $lowScore] as $score) {
            if (!is_finite($score) || $score < 0.0 || $score > 100.0) {
                throw new InvalidArgumentException('A VMAF score lies between 0 and 100.');
            }
        }
    }

    /**
     * @param array<string, mixed> $stored
     *
     * @throws InvalidArgumentException when the stored result breaks an invariant
     */
    public static function fromArray(array $stored): self
    {
        return new self(
            (int) $stored['estimatedBytes'],
            (int) $stored['samples'],
            (string) $stored['model'],
            (float) $stored['meanScore'],
            (float) $stored['lowScore'],
            ScoreBasis::from((string) $stored['basis']),
        );
    }

    /** @return array{estimatedBytes: int, samples: int, model: string, meanScore: float, lowScore: float, basis: string} */
    public function toArray(): array
    {
        return [
            'estimatedBytes' => $this->estimatedBytes,
            'samples' => $this->samples,
            'model' => $this->model,
            'meanScore' => $this->meanScore,
            'lowScore' => $this->lowScore,
            'basis' => $this->basis->value,
        ];
    }
}
