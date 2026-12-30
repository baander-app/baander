<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\ValueObject\MarkColor;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What a member marked on a page; nobody else sees it',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'kind' => new OA\Schema(type: 'string', enum: ['bookmark', 'highlight']),
        'page' => new OA\Schema(type: 'integer', minimum: 1, description: 'It can lie past the end when a shorter file took the place of the one that was marked; the last page is opened then'),
        'note' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text with line breaks. The notes of joined issues can be longer than one that a member sends'),
        'text' => new OA\Schema(type: 'string', nullable: true, description: 'The passage of a highlight as plain text; null for a bookmark'),
        'color' => new OA\Schema(type: 'string', nullable: true, enum: self::COLORS, description: 'Null for a bookmark'),
        'lines' => new OA\Schema(
            type: 'array',
            nullable: true,
            description: 'The box of each line of a highlight: left, top, right and bottom in ten-thousandths of the page as it is drawn; null for a bookmark',
            items: new OA\Schema(type: 'array', minItems: 4, maxItems: 4, items: new OA\Schema(type: 'integer', minimum: 0, maximum: 10000)),
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'kind', 'page', 'note', 'text', 'color', 'lines', 'createdAt', 'updatedAt'],
    component: 'PageMarkResource',
)]
final class PageMarkResource extends AbstractResource
{
    public const array COLORS = [MarkColor::Yellow->value, MarkColor::Green->value, MarkColor::Blue->value, MarkColor::Pink->value];

    /**
     * @param PageMark $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId->toString(),
            'kind' => $source->passage === null ? 'bookmark' : 'highlight',
            'page' => $source->page,
            'note' => $source->note,
            'text' => $source->passage?->text,
            'color' => $source->passage?->color->value,
            'lines' => $source->passage?->lines,
            'createdAt' => $source->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $source->updatedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
