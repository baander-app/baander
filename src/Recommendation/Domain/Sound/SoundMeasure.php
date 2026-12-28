<?php

declare(strict_types=1);

namespace App\Recommendation\Domain\Sound;

use InvalidArgumentException;

/**
 * Reduces the features of a song to a few numbers whose distance says how alike two songs sound.
 * The weights are the directions that tell genres apart, learned from labelled music.
 */
final class SoundMeasure
{
    /** Raise it when the picture, the features or the weights change: every song is then measured again. */
    public const int VERSION = 1;

    public const int COUNT = 16;

    /** A feature further from its mean than this many deviations is no more unusual. */
    private const float CLIP = 4.0;

    /**
     * @param list<float> $features
     *
     * @return list<float>
     */
    public static function measure(array $features): array
    {
        if (count($features) !== SoundFeatures::COUNT) {
            throw new InvalidArgumentException('A sound is measured from all of its features.');
        }
        $scaled = array_map(
            static fn (float $value, float $mean, float $deviation): float => max(-self::CLIP, min(self::CLIP, ($value - $mean) / $deviation)),
            $features,
            SoundWeights::MEANS,
            SoundWeights::DEVIATIONS,
        );

        return array_map(
            static fn (array $weights): float => array_sum(array_map(static fn (float $weight, float $value): float => $weight * $value, $weights, $scaled)),
            SoundWeights::WEIGHTS,
        );
    }
}
