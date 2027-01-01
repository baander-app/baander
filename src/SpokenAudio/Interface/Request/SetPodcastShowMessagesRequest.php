<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'notify' => new OA\Schema(type: 'boolean', description: 'Whether the member gets a message about new episodes'),
    ],
    required: ['notify'],
    component: 'SetPodcastShowMessagesRequest',
)]
final readonly class SetPodcastShowMessagesRequest
{
    public function __construct(public bool $notify) {}
}
