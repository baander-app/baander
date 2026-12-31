<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\IssueCopyDetail;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A file that holds the issue',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'path' => new OA\Schema(type: 'string', description: 'Below the folder of the library'),
        'size' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
        'available' => new OA\Schema(type: 'boolean', description: 'Whether the last scan found the file'),
        'hasText' => new OA\Schema(type: 'boolean', description: 'Whether the file has a text layer, words that the server recognized left aside'),
        'pageCount' => new OA\Schema(type: 'integer', nullable: true, minimum: 1),
    ],
    required: ['publicId', 'path', 'size', 'available', 'hasText', 'pageCount'],
    component: 'IssueCopyResource',
)]
final class IssueCopyResource extends AbstractResource
{
    /**
     * @param IssueCopyDetail $source
     *
     * @return array{publicId: string, path: string, size: int, available: bool, hasText: bool, pageCount: ?int}
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'path' => $source->path,
            'size' => $source->size,
            'available' => $source->available,
            'hasText' => $source->hasText,
            'pageCount' => $source->pageCount,
        ];
    }
}
