<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\IssueSummary;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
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
        'kind' => new OA\Schema(type: 'string', enum: ['magazine', 'comic'], description: 'A comic has pictures for pages and no words: nothing of it can be searched or selected'),
        'designation' => new OA\Schema(ref: IssueDesignationResource::class),
        'pageCount' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, description: 'Null unless the issue is readable'),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true, description: 'A picture of the whole first page'),
        'state' => new OA\Schema(
            type: 'string',
            enum: self::STATES,
            description: 'Why the pages can or cannot be shown: `damaged` files cannot be read, `encrypted` ones need a password, `unsupported` means that this server cannot open such files safely, and `unavailable`, which only administrators see, that no file is there',
        ),
        'reading' => new OA\Schema(ref: ReadingStateResource::class),
        'libraryPublicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
    ],
    required: ['publicId', 'publication', 'kind', 'designation', 'pageCount', 'coverUrl', 'state', 'reading', 'libraryPublicId'],
    component: 'IssueSummaryResource',
)]
final class IssueSummaryResource extends AbstractResource
{
    public const array STATES = ['readable', 'damaged', 'encrypted', 'unsupported', 'unavailable'];

    /**
     * @param IssueSummary $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'publication' => [
                'publicId' => $source->publicationPublicId,
                'title' => $source->publicationTitle,
                'rightToLeft' => $source->isRightToLeft,
                'language' => $source->language,
            ],
            'kind' => $source->kind->value,
            'designation' => IssueDesignationResource::from($source->designation),
            'pageCount' => $source->pageCount,
            'coverUrl' => $source->coverPublicId === null ? null : '/api/images/' . $source->coverPublicId . '/file',
            'state' => $source->condition->value ?? 'unavailable',
            'reading' => ReadingStateResource::from($source->reading),
            'libraryPublicId' => $source->libraryPublicId,
        ];
    }
}
