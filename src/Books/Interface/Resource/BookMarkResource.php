<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\PlacedMark;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\MarkColor;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What a member marked in a book; nobody else sees it',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'kind' => new OA\Schema(type: 'string', enum: ['bookmark', 'highlight']),
        'section' => new OA\Schema(type: 'integer', minimum: 1, description: 'The number of the section'),
        'start' => new OA\Schema(type: 'integer', minimum: 0, description: 'The character before which a bookmark stands, or the first one of a highlight'),
        'end' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, description: 'The character behind a highlight, in the same section; null for a bookmark'),
        'text' => new OA\Schema(type: 'string', nullable: true, description: 'The passage of a highlight as plain text, with a line for each paragraph; null for a bookmark'),
        'color' => new OA\Schema(type: 'string', nullable: true, enum: self::COLORS, description: 'Null for a bookmark'),
        'words' => new OA\Schema(type: 'string', nullable: true, description: 'The first words behind a bookmark, by which a person knows the place; null for a highlight and at the end of a section'),
        'note' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text with line breaks. The notes of joined books can be longer than one that a member sends'),
        'chapter' => new OA\Schema(type: 'string', nullable: true, description: 'The title of the innermost chapter; null before the first one'),
        'progress' => new OA\Schema(type: 'number', format: 'float', minimum: 0, maximum: 1, description: 'The share of the book before the mark'),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'kind', 'section', 'start', 'end', 'text', 'color', 'words', 'note', 'chapter', 'progress', 'createdAt', 'updatedAt'],
    component: 'BookMarkResource',
)]
final class BookMarkResource extends AbstractResource
{
    public const array COLORS = [MarkColor::Yellow->value, MarkColor::Green->value, MarkColor::Blue->value, MarkColor::Pink->value];

    /**
     * @param PlacedMark $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->mark->publicId->toString(),
            'kind' => $source->mark->highlight === null ? 'bookmark' : 'highlight',
            'section' => $source->place->section,
            'start' => $source->place->character,
            'end' => $source->end,
            'text' => $source->text,
            'color' => $source->mark->highlight?->color->value,
            'words' => $source->mark->highlight === null ? $source->mark->anchor->firstWords($source->chapter) : null,
            'note' => $source->mark->note,
            'chapter' => $source->chapter,
            'progress' => $source->share,
            'createdAt' => $source->mark->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $source->mark->updatedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
