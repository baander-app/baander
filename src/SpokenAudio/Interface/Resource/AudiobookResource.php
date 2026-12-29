<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ListenedBook;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An audiobook as a member sees it',
    allOf: [
        new OA\Schema(ref: AudiobookSummaryResource::class),
        new OA\Schema(
            type: 'object',
            properties: ['listening' => new OA\Schema(ref: ListeningStateResource::class)],
            required: ['listening'],
        ),
    ],
    component: 'AudiobookResource',
)]
final class AudiobookResource extends AbstractResource
{
    /**
     * @param ListenedBook $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...AudiobookSummaryResource::from($source->summary),
            'listening' => ListeningStateResource::from($source->listening),
        ];
    }
}
