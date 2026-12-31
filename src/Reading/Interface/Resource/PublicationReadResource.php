<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\PublicationRead;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'The issues of a title that were marked as read together. Send it back as it is to undo that',
    type: 'object',
    properties: [
        'readAt' => new OA\Schema(type: 'string', format: 'date-time', description: 'Names these issues; with six fractional digits, all of which count'),
        'issues' => new OA\Schema(type: 'integer', minimum: 0, description: 'How many were marked'),
        'places' => new OA\Schema(
            type: 'array',
            description: 'The issues among them that lost their page',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'issue' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                    'page' => new OA\Schema(type: 'integer', minimum: 1),
                ],
                required: ['issue', 'page'],
            ),
        ),
    ],
    required: ['readAt', 'issues', 'places'],
    component: 'PublicationReadResource',
)]
final class PublicationReadResource extends AbstractResource
{
    /**
     * @param PublicationRead $source
     *
     * @return array{readAt: string, issues: int, places: list<array{issue: string, page: int}>}
     */
    public static function from(mixed $source): array
    {
        return [
            'readAt' => $source->readAt->format('Y-m-d\TH:i:s.uP'),
            'issues' => $source->issues,
            'places' => array_map(
                static fn (string $issue, int $page): array => ['issue' => $issue, 'page' => $page],
                array_keys($source->places),
                array_values($source->places),
            ),
        ];
    }
}
