<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'sourceDurationSeconds' => new OA\Schema(type: 'number', nullable: true, minimum: 0),
        'fileEndSourceEpisodeId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'fileEndSuccessor' => new OA\Schema(ref: ViewingRowResource::class, nullable: true),
        'sourceEpisodeId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'sourceVideoId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'fileHash' => new OA\Schema(type: 'string'),
        'creditsStartSeconds' => new OA\Schema(type: 'number', nullable: true, minimum: 0),
        'successor' => new OA\Schema(ref: ViewingRowResource::class, nullable: true),
        'successorStartSeconds' => new OA\Schema(type: 'number', nullable: true, minimum: 0),
    ],
    required: ['sourceDurationSeconds', 'fileEndSourceEpisodeId', 'fileEndSuccessor', 'sourceEpisodeId', 'sourceVideoId', 'fileHash', 'creditsStartSeconds', 'successor', 'successorStartSeconds'],
    component: 'EpisodeSuccessorResource',
)]
final class EpisodeSuccessorResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));
        $source['fileEndSuccessor'] = $source['fileEndSuccessor'] === null ? null : ViewingRowResource::from($source['fileEndSuccessor']);
        $source['successor'] = $source['successor'] === null ? null : ViewingRowResource::from($source['successor']);
        return array_intersect_key($source, array_flip(['sourceDurationSeconds', 'fileEndSourceEpisodeId', 'fileEndSuccessor', 'sourceEpisodeId', 'sourceVideoId', 'fileHash', 'creditsStartSeconds', 'successor', 'successorStartSeconds']));
    }
}
