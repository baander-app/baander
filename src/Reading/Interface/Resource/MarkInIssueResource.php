<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\MarkInIssue;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    allOf: [
        new OA\Schema(ref: PageMarkResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'issue' => new OA\Schema(
                    type: 'object',
                    properties: [
                        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                        'publication' => new OA\Schema(
                            type: 'object',
                            properties: [
                                'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                                'title' => new OA\Schema(type: 'string'),
                                'rightToLeft' => new OA\Schema(type: 'boolean', description: 'Whether the title is read from right to left'),
                                'language' => new OA\Schema(type: 'string', nullable: true, pattern: '^[a-z]{2}$', description: 'The language of the pages as a code of two letters. Null while it is not known; the pictures of a comic do not tell it'),
                            ],
                            required: ['publicId', 'title', 'rightToLeft', 'language'],
                        ),
                        'kind' => new OA\Schema(type: 'string', enum: ['magazine', 'comic']),
                        'designation' => new OA\Schema(ref: IssueDesignationResource::class),
                        'pageCount' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, description: 'Null unless the issue is readable'),
                        'coverUrl' => new OA\Schema(type: 'string', nullable: true, description: 'A picture of the whole first page'),
                    ],
                    required: ['publicId', 'publication', 'kind', 'designation', 'pageCount', 'coverUrl'],
                ),
            ],
            required: ['issue'],
        ),
    ],
    component: 'MarkInIssueResource',
)]
final class MarkInIssueResource extends AbstractResource
{
    private const array ISSUE_FIELDS = ['publicId', 'publication', 'kind', 'designation', 'pageCount', 'coverUrl'];

    /**
     * @param MarkInIssue $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...PageMarkResource::from($source->mark),
            'issue' => array_intersect_key(IssueSummaryResource::from($source->issue), array_flip(self::ISSUE_FIELDS)),
        ];
    }
}
