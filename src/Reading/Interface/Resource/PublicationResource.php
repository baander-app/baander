<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\PublicationSummary;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A magazine, a newspaper, a comic or another title with its issues',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'title' => new OA\Schema(type: 'string'),
        'rightToLeft' => new OA\Schema(type: 'boolean', description: 'Whether the title is read from right to left'),
        'language' => new OA\Schema(type: 'string', nullable: true, pattern: '^[a-z]{2}$', description: 'The language of the pages as a code of two letters. Null while it is not known; the pictures of a comic do not tell it'),
        'libraryPublicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'issueCount' => new OA\Schema(type: 'integer', minimum: 0),
        'unreadCount' => new OA\Schema(type: 'integer', minimum: 0),
        'startedCount' => new OA\Schema(type: 'integer', minimum: 0, description: 'The unread issues that the member began'),
        'loved' => new OA\Schema(type: 'boolean', description: 'Whether the member loves the title'),
        'latestIssue' => new OA\Schema(ref: IssueSummaryResource::class, nullable: true),
    ],
    required: ['publicId', 'title', 'rightToLeft', 'language', 'libraryPublicId', 'issueCount', 'unreadCount', 'startedCount', 'loved', 'latestIssue'],
    component: 'PublicationResource',
)]
final class PublicationResource extends AbstractResource
{
    /**
     * @param PublicationSummary $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'title' => $source->title,
            'rightToLeft' => $source->isRightToLeft,
            'language' => $source->language,
            'libraryPublicId' => $source->libraryPublicId,
            'issueCount' => $source->issueCount,
            'unreadCount' => $source->unreadCount,
            'startedCount' => $source->startedCount,
            'loved' => $source->isLoved,
            'latestIssue' => $source->latestIssue === null ? null : IssueSummaryResource::from($source->latestIssue),
        ];
    }
}
