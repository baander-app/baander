<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Domain\ValueObject\PageWord;
use App\Reading\Domain\ValueObject\PageWords;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'The words of a page where they are drawn. They come from the file and are plain: show them as text, never as markup',
    type: 'object',
    properties: [
        'page' => new OA\Schema(type: 'integer', minimum: 1),
        'matches' => new OA\Schema(type: 'integer', minimum: 0, description: 'How many finds of the query are on the page; a phrase and a divided word are one'),
        'words' => new OA\Schema(
            type: 'array',
            description: 'In the order in which one reads them',
            maxItems: PageWords::MAX,
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'text' => new OA\Schema(type: 'string', description: 'Without a hyphen that only divides the word at the end of a line'),
                    'box' => new OA\Schema(
                        type: 'array',
                        description: 'Left, top, right and bottom in ten-thousandths of the page as it is drawn',
                        minItems: 4,
                        maxItems: 4,
                        items: new OA\Schema(type: 'integer', minimum: 0, maximum: 10000),
                    ),
                    'line' => new OA\Schema(type: 'integer', minimum: 0, description: 'The same for the words of one line'),
                    'block' => new OA\Schema(type: 'integer', minimum: 0, description: 'The same for the words of one paragraph'),
                    'continues' => new OA\Schema(type: 'boolean', description: 'Whether the next word belongs to the same word, without a space between'),
                    'match' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, description: 'The find that the word is a part of'),
                ],
                required: ['text', 'box', 'line', 'block', 'continues', 'match'],
            ),
        ),
    ],
    required: ['page', 'matches', 'words'],
    component: 'PageWordsResource',
)]
final class PageWordsResource extends AbstractResource
{
    /**
     * @param PageWords $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'page' => $source->page,
            'matches' => $source->matches,
            'words' => array_map(static fn (PageWord $word): array => [
                'text' => $word->text,
                'box' => $word->box,
                'line' => $word->line,
                'block' => $word->block,
                'continues' => $word->continues,
                'match' => $word->match,
            ], $source->words),
        ];
    }
}
