<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\PlacedFind;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'Searched words that stand close together in a book',
    type: 'object',
    properties: [
        'section' => new OA\Schema(type: 'integer', minimum: 1, description: 'The number of the section'),
        'words' => new OA\Schema(
            type: 'array',
            minItems: 1,
            description: 'Each word or phrase as its first character and the one behind its last. The first begins the find',
            items: new OA\Schema(type: 'array', minItems: 2, maxItems: 2, items: new OA\Schema(type: 'integer', minimum: 0)),
        ),
        'chapter' => new OA\Schema(type: 'string', nullable: true, description: 'The title of the innermost chapter; null before the first one'),
        'progress' => new OA\Schema(type: 'number', format: 'float', minimum: 0, maximum: 1, description: 'The share of the book before the words'),
        'line' => new OA\Schema(
            type: 'array',
            description: 'One line of the text around the words, cut into pieces that together are the line. The text comes from the book and is plain: show it as text, never as markup',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'text' => new OA\Schema(type: 'string'),
                    'match' => new OA\Schema(type: 'boolean', description: 'Whether the piece is a word that was searched'),
                ],
                required: ['text', 'match'],
            ),
        ),
    ],
    required: ['section', 'words', 'chapter', 'progress', 'line'],
    component: 'BookFindResource',
)]
final class BookFindResource extends AbstractResource
{
    /**
     * @param PlacedFind $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'section' => $source->find->section,
            'words' => $source->find->words,
            'chapter' => $source->chapter,
            'progress' => $source->share,
            'line' => $source->find->line->pieces,
        ];
    }
}
