<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\MatchingPage;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A page that holds the searched words',
    type: 'object',
    properties: [
        'page' => new OA\Schema(type: 'integer', minimum: 1),
        'line' => new OA\Schema(
            type: 'array',
            description: 'One line of the page\'s text around the match, cut into pieces that together are the line. The text comes from the file and is plain: show it as text, never as markup',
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
    required: ['page', 'line'],
    component: 'MatchingPageResource',
)]
final class MatchingPageResource extends AbstractResource
{
    /**
     * @param MatchingPage $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return ['page' => $source->page, 'line' => $source->line->pieces];
    }
}
