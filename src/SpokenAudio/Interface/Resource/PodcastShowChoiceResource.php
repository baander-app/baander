<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ShowChoice;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'How the member hears a show',
    type: 'object',
    properties: [
        'oldestFirst' => new OA\Schema(type: 'boolean', description: 'False lists the newest episode first'),
        'speed' => new OA\Schema(type: 'number', nullable: true, minimum: 0.5, maximum: 3, description: 'Null while the setting spoken_audio.speed_percent of the member holds'),
        'notify' => new OA\Schema(type: 'boolean', description: 'Whether the member is told about new episodes'),
    ],
    required: ['oldestFirst', 'speed', 'notify'],
    component: 'PodcastShowChoiceResource',
)]
final class PodcastShowChoiceResource extends AbstractResource
{
    /**
     * @param ShowChoice $source
     *
     * @return array{oldestFirst: bool, speed: ?float, notify: bool}
     */
    public static function from(mixed $source): array
    {
        return ['oldestFirst' => $source->oldestFirst, 'speed' => $source->speed?->factor(), 'notify' => $source->notify];
    }
}
