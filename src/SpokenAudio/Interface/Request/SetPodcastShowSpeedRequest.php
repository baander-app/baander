<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'speed' => new OA\Schema(type: 'number', nullable: true, minimum: 0.5, maximum: 3, description: 'In steps of 0.05. Null lets the show follow the default speed again'),
    ],
    required: ['speed'],
    component: 'SetPodcastShowSpeedRequest',
)]
final readonly class SetPodcastShowSpeedRequest
{
    public function __construct(public ?float $speed) {}
}
