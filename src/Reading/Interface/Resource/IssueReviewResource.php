<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\IssueReview;
use App\Reading\Application\Query\IssueReviewReason;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A file that cannot be read, or whose name does not say which issue it holds',
    type: 'object',
    properties: [
        'issue' => new OA\Schema(ref: IssueSummaryResource::class),
        'copy' => new OA\Schema(
            type: 'object',
            properties: [
                'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                'path' => new OA\Schema(type: 'string', description: 'Below the folder of the library'),
            ],
            required: ['publicId', 'path'],
        ),
        'reason' => new OA\Schema(type: 'string', enum: [IssueReviewReason::class]),
    ],
    required: ['issue', 'copy', 'reason'],
    component: 'IssueReviewResource',
)]
final class IssueReviewResource extends AbstractResource
{
    /**
     * @param IssueReview $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'issue' => IssueSummaryResource::from($source->issue),
            'copy' => ['publicId' => $source->copyPublicId, 'path' => $source->path],
            'reason' => $source->reason->value,
        ];
    }
}
