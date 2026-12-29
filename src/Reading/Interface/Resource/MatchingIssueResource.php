<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\MatchingIssue;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'issue' => new OA\Schema(ref: IssueSummaryResource::class),
        'pages' => new OA\Schema(type: 'array', description: 'In the order of the issue', minItems: 1, items: new OA\Schema(ref: MatchingPageResource::class)),
    ],
    required: ['issue', 'pages'],
    component: 'MatchingIssueResource',
)]
final class MatchingIssueResource extends AbstractResource
{
    /**
     * @param MatchingIssue $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'issue' => IssueSummaryResource::from($source->issue),
            'pages' => MatchingPageResource::collection($source->pages),
        ];
    }
}
