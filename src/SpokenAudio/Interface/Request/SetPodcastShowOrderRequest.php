<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'oldestFirst' => new OA\Schema(type: 'boolean', description: 'Also decides whether Continue Listening offers the next episode of the show'),
    ],
    required: ['oldestFirst'],
    component: 'SetPodcastShowOrderRequest',
)]
final readonly class SetPodcastShowOrderRequest
{
    public function __construct(public bool $oldestFirst) {}
}
