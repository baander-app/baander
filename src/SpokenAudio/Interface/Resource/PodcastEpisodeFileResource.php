<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\EpisodeFile;
use App\SpokenAudio\Domain\ValueObject\FileFailure;
use App\SpokenAudio\Domain\ValueObject\FileState;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'How far the server is with the file of an episode',
    type: 'object',
    properties: [
        'state' => new OA\Schema(type: 'string', enum: [FileState::class], description: 'The episode plays in the state `kept`'),
        'percent' => new OA\Schema(type: 'integer', nullable: true, minimum: 0, maximum: 99, description: 'Null while the size is not known'),
        'failure' => new OA\Schema(type: 'string', nullable: true, enum: [FileFailure::class], description: 'In the state `failed`'),
    ],
    required: ['state', 'percent', 'failure'],
    component: 'PodcastEpisodeFileResource',
)]
final class PodcastEpisodeFileResource extends AbstractResource
{
    /**
     * @param EpisodeFile $source
     *
     * @return array{state: string, percent: ?int, failure: ?string}
     */
    public static function from(mixed $source): array
    {
        return ['state' => $source->state->value, 'percent' => $source->percent, 'failure' => $source->failure?->value];
    }
}
