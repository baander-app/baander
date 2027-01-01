<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\DTO\BroughtList;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What a list of podcasts has. Those that are neither known nor added have an address that the server does not ask.',
    type: 'object',
    properties: [
        'found' => new OA\Schema(type: 'integer', description: 'The podcasts of the list, each address once'),
        'known' => new OA\Schema(type: 'integer', description: 'Those that the library had already'),
        'added' => new OA\Schema(type: 'integer', description: 'Those that the server subscribes to now'),
    ],
    required: ['found', 'known', 'added'],
    component: 'BroughtPodcastListResource',
)]
final class BroughtPodcastListResource extends AbstractResource
{
    /**
     * @param BroughtList $source
     *
     * @return array<string, int>
     */
    public static function from(mixed $source): array
    {
        return ['found' => $source->found, 'known' => $source->known, 'added' => $source->added];
    }
}
