<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ListeningState;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'Where the member stands in a book or an episode. A started one has a position, a finished one has finishedAt, and a new one neither',
    type: 'object',
    properties: [
        'position' => new OA\Schema(
            description: 'Where to continue; null opens the item at its beginning',
            type: 'object',
            nullable: true,
            properties: [
                'file' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'One of the files that play now; for an episode its own ID'),
                'offsetMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0, description: 'From the beginning of the file'),
                'timeMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0, description: 'From the beginning of the item'),
            ],
            required: ['file', 'offsetMs', 'timeMs'],
        ),
        'finishedAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'When the last minute was reached or the member marked the item as finished'),
        'speed' => new OA\Schema(type: 'number', nullable: true, minimum: 0.5, maximum: 3, description: 'That of the show for an episode. Null while the setting spoken_audio.speed_percent of the member holds'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'The time of the newest report'),
    ],
    required: ['position', 'finishedAt', 'speed', 'updatedAt'],
    component: 'ListeningStateResource',
)]
final class ListeningStateResource extends AbstractResource
{
    /**
     * @param ListeningState $source
     *
     * @return array{position: ?array{file: string, offsetMs: int, timeMs: int}, finishedAt: ?string, speed: ?float, updatedAt: ?string}
     */
    public static function from(mixed $source): array
    {
        return [
            'position' => $source->place === null ? null : [
                'file' => $source->place->file,
                'offsetMs' => $source->place->offset,
                'timeMs' => $source->place->time,
            ],
            'finishedAt' => $source->finishedAt?->format(DateTimeInterface::ATOM),
            'speed' => $source->speed?->factor(),
            'updatedAt' => $source->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }
}
