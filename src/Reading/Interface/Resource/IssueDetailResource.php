<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\IssueDetail;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    allOf: [
        new OA\Schema(ref: IssueSummaryResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'pageSizes' => new OA\Schema(
                    type: 'array',
                    description: 'Width and height of each page in points; empty unless the issue is readable',
                    items: new OA\Schema(type: 'array', minItems: 2, maxItems: 2, items: new OA\Schema(type: 'number')),
                ),
                'hasText' => new OA\Schema(type: 'boolean', description: 'Whether any page has a text layer'),
                'canDownload' => new OA\Schema(type: 'boolean', description: 'Whether the member may save the original file'),
                'copies' => new OA\Schema(type: 'array', description: 'For administrators only; the first is the one that is shown', items: new OA\Schema(ref: IssueCopyResource::class)),
            ],
            required: ['pageSizes', 'hasText', 'canDownload'],
        ),
    ],
    component: 'IssueDetailResource',
)]
final class IssueDetailResource extends AbstractResource
{
    /**
     * @param IssueDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...IssueSummaryResource::from($source->summary),
            'pageSizes' => $source->pageSizes,
            'hasText' => $source->hasText,
            'canDownload' => $source->canDownload,
            ...($source->copies === null ? [] : ['copies' => IssueCopyResource::collection($source->copies)]),
        ];
    }
}
