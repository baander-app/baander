<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\ReadingState;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'Where the member stands in the issue',
    type: 'object',
    properties: [
        'page' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, description: 'The page to open; null opens the first one'),
        'readAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'When the last page was shown or the member marked the issue as read'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'The time of the newest report'),
    ],
    required: ['page', 'readAt', 'updatedAt'],
    component: 'ReadingStateResource',
)]
final class ReadingStateResource extends AbstractResource
{
    /**
     * @param ReadingState $source
     *
     * @return array{page: ?int, readAt: ?string, updatedAt: ?string}
     */
    public static function from(mixed $source): array
    {
        return [
            'page' => $source->page,
            'readAt' => $source->readAt?->format(DateTimeInterface::ATOM),
            'updatedAt' => $source->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }
}
