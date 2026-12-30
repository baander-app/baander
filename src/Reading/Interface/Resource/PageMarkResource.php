<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Domain\Model\PageMark;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What a member marked on a page; nobody else sees it',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'kind' => new OA\Schema(type: 'string', enum: ['bookmark']),
        'page' => new OA\Schema(type: 'integer', minimum: 1, description: 'It can lie past the end when a shorter file took the place of the one that was marked; the last page is opened then'),
        'note' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text with line breaks. The notes of joined issues can be longer than one that a member sends'),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'kind', 'page', 'note', 'createdAt', 'updatedAt'],
    component: 'PageMarkResource',
)]
final class PageMarkResource extends AbstractResource
{
    /**
     * @param PageMark $source
     *
     * @return array{publicId: string, kind: 'bookmark', page: int, note: ?string, createdAt: string, updatedAt: string}
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId->toString(),
            'kind' => 'bookmark',
            'page' => $source->page,
            'note' => $source->note,
            'createdAt' => $source->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $source->updatedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
