<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'placementId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'episodeId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'episodeNumber' => new OA\Schema(type: 'integer', nullable: true),
        'episodeTitle' => new OA\Schema(type: 'string'),
        'videoFileId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'filePath' => new OA\Schema(type: 'string'),
        'startSeconds' => new OA\Schema(type: 'number', nullable: true),
        'endSeconds' => new OA\Schema(type: 'number', nullable: true),
        'source' => new OA\Schema(type: 'string', nullable: true, enum: ['manual', 'chapter', 'fingerprint']),
        'noIntro' => new OA\Schema(type: 'boolean'),
    ],
    required: ['placementId', 'episodeId', 'episodeNumber', 'episodeTitle', 'videoFileId', 'filePath', 'startSeconds', 'endSeconds', 'source', 'noIntro'],
    component: 'IntroDecisionResource',
)]
final class IntroDecisionResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'placementId' => $source['placementId'],
            'episodeId' => $source['episodeId'],
            'episodeNumber' => $source['episodeNumber'],
            'episodeTitle' => $source['episodeTitle'],
            'videoFileId' => $source['videoFileId'],
            'filePath' => $source['filePath'],
            'startSeconds' => $source['startSeconds'],
            'endSeconds' => $source['endSeconds'],
            'source' => $source['source'],
            'noIntro' => $source['noIntro'],
        ];
    }
}
