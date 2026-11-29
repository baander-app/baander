<?php

declare(strict_types=1);

namespace App\Shared\Interface\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class EqSettings extends Constraint
{
    public function __construct(public readonly bool $allowLegacy = true)
    {
        parent::__construct();
    }

    public static function structure(bool $versioned): Assert\Collection
    {
        $fields = [
            'enabled' => [new Assert\NotNull(), new Assert\Type('bool')],
            'bands' => new Assert\Sequentially([
                new Assert\NotNull(),
                new Assert\Type('list'),
                new Assert\Count(exactly: 10),
                new Assert\All([
                    new Assert\Sequentially([
                        new Assert\NotNull(),
                        new Assert\Type('associative_array'),
                        new Assert\Collection(
                            fields: [
                                'gain' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: -12, max: 12)],
                                'q' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: 0.1, max: 10)],
                            ],
                            allowExtraFields: false,
                            allowMissingFields: false,
                        ),
                    ]),
                ]),
            ]),
            'preset' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Choice(choices: ['FLAT', 'ROCK', 'POP', 'JAZZ', 'CLASSICAL', 'BASS', 'TREBLE', 'VOCAL', 'LOUDNESS'])],
            'compressionEnabled' => [new Assert\NotNull(), new Assert\Type('bool')],
            'compressorThreshold' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: -50, max: 0)],
            'compressorRatio' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: 1, max: 20)],
            'compressorKnee' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: 0, max: 40)],
            'compressorAttack' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: 0.1, max: 100)],
            'compressorRelease' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: 10, max: 1000)],
            'masterGain' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: -12, max: 12)],
            'normalizationEnabled' => [new Assert\NotNull(), new Assert\Type('bool')],
            'targetLufs' => [new Assert\NotNull(), new Assert\Type('finite-number')],
            'visualizerMode' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Choice(choices: ['enhanced-spectrum', 'circular', 'spectrogram', 'particles', 'spectrum', 'meters', 'phase'])],
            'stereoEnabled' => [new Assert\NotNull(), new Assert\Type('bool')],
            'stereoWidth' => [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: 0, max: 2)],
            'stereoMode' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Choice(choices: ['normal', 'mid', 'side'])],
            'crossfeedEnabled' => [new Assert\NotNull(), new Assert\Type('bool')],
            'crossfeedPreset' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Choice(choices: ['light', 'normal', 'heavy'])],
            'loudnessContourEnabled' => [new Assert\NotNull(), new Assert\Type('bool')],
            'chainOrder' => new Assert\Sequentially([
                new Assert\NotNull(),
                new Assert\Type('list'),
                new Assert\Count(exactly: 6),
                new Assert\Unique(),
                new Assert\All([new Assert\NotNull(), new Assert\Type('string'), new Assert\Choice(choices: ['eq', 'compressor', 'stereo', 'crossfeed', 'loudness', 'masterGain'])]),
            ]),
        ];
        if ($versioned) {
            $fields += [
                'schemaVersion' => [new Assert\IdenticalTo(1)],
                'eqMode' => [new Assert\NotNull(), new Assert\Choice(choices: ['graphic', 'parametric'])],
                'preampDb' => self::number(-24, 24),
                'filters' => new Assert\Sequentially([
                    new Assert\NotNull(), new Assert\Type('list'), new Assert\Count(max: 15),
                    new Assert\All([new Assert\Sequentially([
                        new Assert\Type('associative_array'),
                        new Assert\Collection(fields: [
                            'enabled' => [new Assert\NotNull(), new Assert\Type('bool')],
                            'type' => [new Assert\NotNull(), new Assert\Choice(choices: ['peaking', 'lowshelf', 'highshelf'])],
                            'frequency' => self::number(20, 20000),
                            'gain' => self::number(-24, 24),
                            'q' => self::number(0.1, 20),
                        ]),
                    ])]),
                ]),
            ];
        }

        return new Assert\Collection(fields: $fields, allowExtraFields: false, allowMissingFields: false);
    }

    /** @return list<Constraint> */
    private static function number(float $min, float $max): array
    {
        return [new Assert\NotNull(), new Assert\Type('finite-number'), new Assert\Range(min: $min, max: $max)];
    }
}
