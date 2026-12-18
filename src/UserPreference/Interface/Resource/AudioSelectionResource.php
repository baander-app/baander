<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\UserPreference\Application\DTO\AudioSelectionView;
use OpenApi\Spec as OA;

#[OA\Schema(type: 'object', properties: [
    'version' => new OA\Schema(type: 'integer', minimum: 0),
    'choice' => new OA\Schema(type: 'object', nullable: true, properties: [
        'language' => new OA\Schema(type: 'string'),
        'channels' => new OA\Schema(type: 'integer', minimum: 1),
        'commentary' => new OA\Schema(type: 'boolean'),
    ], required: ['language', 'channels', 'commentary']),
    'effectiveTrackKey' => new OA\Schema(type: 'string', nullable: true),
    'source' => new OA\Schema(type: 'string', enum: ['source', 'series']),
], required: ['version', 'choice', 'effectiveTrackKey', 'source'], component: 'AudioSelectionResource')]
final class AudioSelectionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof AudioSelectionView);
        return ['version' => $source->version, 'choice' => $source->choice, 'effectiveTrackKey' => $source->effectiveTrackKey, 'source' => $source->source];
    }
}
