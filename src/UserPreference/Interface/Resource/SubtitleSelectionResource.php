<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\UserPreference\Application\DTO\SubtitleSelectionView;
use OpenApi\Spec as OA;

#[OA\Schema(type: 'object', properties: [
    'version' => new OA\Schema(type: 'integer', minimum: 0),
    'choice' => new OA\Schema(type: 'object', nullable: true, properties: [
        'mode' => new OA\Schema(type: 'string', enum: ['off', 'track']),
        'language' => new OA\Schema(type: 'string', nullable: true),
        'forced' => new OA\Schema(type: 'boolean', nullable: true),
        'sdh' => new OA\Schema(type: 'boolean', nullable: true),
        'title' => new OA\Schema(type: 'string', nullable: true),
    ], required: ['mode', 'language', 'forced', 'sdh', 'title']),
    'effectiveTrackKey' => new OA\Schema(type: 'string', nullable: true),
    'source' => new OA\Schema(type: 'string', enum: ['source', 'account', 'series', 'series_substitute']),
], required: ['version', 'choice', 'effectiveTrackKey', 'source'], component: 'SubtitleSelectionResource')]
final class SubtitleSelectionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof SubtitleSelectionView);
        return ['version' => $source->version, 'choice' => $source->choice, 'effectiveTrackKey' => $source->effectiveTrackKey, 'source' => $source->source];
    }
}
