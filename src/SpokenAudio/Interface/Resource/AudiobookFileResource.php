<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\AudiobookFileDetail;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An audio file of a book',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'path' => new OA\Schema(type: 'string', description: 'Below the folder of the library'),
        'size' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
        'durationMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
        'position' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, description: 'Its place among the files that play; null for one that does not'),
        'condition' => new OA\Schema(type: 'string', enum: [AudioCondition::Readable, AudioCondition::Damaged, AudioCondition::Unsupported], description: 'Why a file cannot be played: `damaged` files hold no audio of a known length, `unsupported` ones another format'),
        'available' => new OA\Schema(type: 'boolean', description: 'Whether the last scan found the file'),
    ],
    required: ['publicId', 'path', 'size', 'durationMs', 'position', 'condition', 'available'],
    component: 'AudiobookFileResource',
)]
final class AudiobookFileResource extends AbstractResource
{
    /**
     * @param AudiobookFileDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'path' => $source->path,
            'size' => $source->size,
            'durationMs' => $source->length,
            'position' => $source->position,
            'condition' => $source->condition->value,
            'available' => $source->available,
        ];
    }
}
