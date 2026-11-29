<?php

declare(strict_types=1);

namespace App\Shared\Interface\Validator;

use OpenApi\Spec as OA;

final class EqSettingsSchema extends OA\Schema
{
    public function __construct(bool $allowLegacy = false)
    {
        if ($allowLegacy) {
            $legacy = new self();
            $versionFields = ['schemaVersion', 'eqMode', 'preampDb', 'filters'];
            $legacy->properties = array_filter(
                $legacy->properties ?? [],
                static fn (OA\Property $property): bool => !in_array($property->property, $versionFields, true),
            ) |> array_values(...);
            $legacy->required = array_diff($legacy->required ?? [], $versionFields) |> array_values(...);
            parent::__construct(oneOf: [$legacy, new self()]);

            return;
        }
        parent::__construct(
            type: 'object',
            properties: [
                'schemaVersion' => new OA\Schema(type: 'integer', enum: [1]),
                'eqMode' => new OA\Schema(type: 'string', enum: ['graphic', 'parametric']),
                'preampDb' => new OA\Schema(type: 'number', minimum: -24, maximum: 24),
                'filters' => new OA\Schema(type: 'array', maxItems: 15, items: new OA\Schema(type: 'object', properties: [
                    'enabled' => new OA\Schema(type: 'boolean'),
                    'type' => new OA\Schema(type: 'string', enum: ['peaking', 'lowshelf', 'highshelf']),
                    'frequency' => new OA\Schema(type: 'number', minimum: 20, maximum: 20000),
                    'gain' => new OA\Schema(type: 'number', minimum: -24, maximum: 24),
                    'q' => new OA\Schema(type: 'number', minimum: 0.1, maximum: 20),
                ], required: ['enabled', 'type', 'frequency', 'gain', 'q'], additionalProperties: false)),
                'enabled' => new OA\Schema(type: 'boolean'),
                'bands' => new OA\Schema(
                    type: 'array',
                    items: new OA\Schema(
                        type: 'object',
                        properties: [
                            'gain' => new OA\Schema(
                                type: 'number',
                                minimum: -12,
                                maximum: 12,
                            ),
                            'q' => new OA\Schema(
                                type: 'number',
                                minimum: 0.1,
                                maximum: 10,
                            ),
                        ],
                        required: ['gain', 'q'],
                        additionalProperties: false,
                    ),
                    minItems: 10,
                    maxItems: 10,
                ),
                'preset' => new OA\Schema(
                    type: 'string',
                    enum: ['FLAT', 'ROCK', 'POP', 'JAZZ', 'CLASSICAL', 'BASS', 'TREBLE', 'VOCAL', 'LOUDNESS'],
                ),
                'compressionEnabled' => new OA\Schema(type: 'boolean'),
                'compressorThreshold' => new OA\Schema(
                    type: 'number',
                    minimum: -50,
                    maximum: 0,
                ),
                'compressorRatio' => new OA\Schema(
                    type: 'number',
                    minimum: 1,
                    maximum: 20,
                ),
                'compressorKnee' => new OA\Schema(
                    type: 'number',
                    minimum: 0,
                    maximum: 40,
                ),
                'compressorAttack' => new OA\Schema(
                    type: 'number',
                    minimum: 0.1,
                    maximum: 100,
                ),
                'compressorRelease' => new OA\Schema(
                    type: 'number',
                    minimum: 10,
                    maximum: 1000,
                ),
                'masterGain' => new OA\Schema(
                    type: 'number',
                    minimum: -12,
                    maximum: 12,
                ),
                'normalizationEnabled' => new OA\Schema(type: 'boolean'),
                'targetLufs' => new OA\Schema(type: 'number'),
                'visualizerMode' => new OA\Schema(
                    type: 'string',
                    enum: ['enhanced-spectrum', 'circular', 'spectrogram', 'particles', 'spectrum', 'meters', 'phase'],
                ),
                'stereoEnabled' => new OA\Schema(type: 'boolean'),
                'stereoWidth' => new OA\Schema(
                    type: 'number',
                    minimum: 0,
                    maximum: 2,
                ),
                'stereoMode' => new OA\Schema(
                    type: 'string',
                    enum: ['normal', 'mid', 'side'],
                ),
                'crossfeedEnabled' => new OA\Schema(type: 'boolean'),
                'crossfeedPreset' => new OA\Schema(
                    type: 'string',
                    enum: ['light', 'normal', 'heavy'],
                ),
                'loudnessContourEnabled' => new OA\Schema(type: 'boolean'),
                'chainOrder' => new OA\Schema(
                    type: 'array',
                    items: new OA\Schema(
                        type: 'string',
                        enum: ['eq', 'compressor', 'stereo', 'crossfeed', 'loudness', 'masterGain'],
                    ),
                    minItems: 6,
                    maxItems: 6,
                    uniqueItems: true,
                ),
            ],
            required: [
                'schemaVersion',
                'eqMode',
                'preampDb',
                'filters',
                'enabled',
                'bands',
                'preset',
                'compressionEnabled',
                'compressorThreshold',
                'compressorRatio',
                'compressorKnee',
                'compressorAttack',
                'compressorRelease',
                'masterGain',
                'normalizationEnabled',
                'targetLufs',
                'visualizerMode',
                'stereoEnabled',
                'stereoWidth',
                'stereoMode',
                'crossfeedEnabled',
                'crossfeedPreset',
                'loudnessContourEnabled',
                'chainOrder',
            ],
            additionalProperties: false,
        );
    }
}
