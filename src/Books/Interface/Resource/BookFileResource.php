<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\BookFileDetail;
use App\Books\Domain\ValueObject\BookCondition;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A file that holds a book',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'path' => new OA\Schema(type: 'string', description: 'Below the folder of the library'),
        'size' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
        'state' => new OA\Schema(type: 'string', enum: [BookCondition::class]),
        'characterCount' => new OA\Schema(type: 'integer', minimum: 0, description: 'How long the text is; 0 unless the file is readable'),
        'available' => new OA\Schema(type: 'boolean', description: 'Whether the last scan found the file'),
    ],
    required: ['publicId', 'path', 'size', 'state', 'characterCount', 'available'],
    component: 'BookFileResource',
)]
final class BookFileResource extends AbstractResource
{
    /**
     * @param BookFileDetail $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'path' => $source->path,
            'size' => $source->size,
            'state' => $source->condition->value,
            'characterCount' => $source->characterCount,
            'available' => $source->isAvailable,
        ];
    }
}
