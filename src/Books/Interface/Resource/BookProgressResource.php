<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\ReadingProgress;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'How far the member is in the book',
    type: 'object',
    properties: [
        'progress' => new OA\Schema(type: 'number', format: 'float', nullable: true, minimum: 0, maximum: 1, description: 'The share of the book up to the last character that was in sight at the member\'s place; null opens the book at its beginning'),
        'readAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'When the member reached the back matter or the last page, or marked the book as read'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'The time of the newest report'),
    ],
    required: ['progress', 'readAt', 'updatedAt'],
    component: 'BookProgressResource',
)]
final class BookProgressResource extends AbstractResource
{
    /**
     * @param ReadingProgress $source
     *
     * @return array{progress: ?float, readAt: ?string, updatedAt: ?string}
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'progress' => $source->share,
            'readAt' => $source->readAt?->format(DateTimeInterface::ATOM),
            'updatedAt' => $source->updatedAt?->format(DateTimeInterface::ATOM),
        ];
    }
}
