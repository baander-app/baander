<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: ['finished' => new OA\Schema(type: 'boolean', description: 'False removes the mark and the position')],
    required: ['finished'],
    component: 'SetAudiobookFinishedRequest',
)]
final readonly class SetAudiobookFinishedRequest
{
    public function __construct(public bool $finished) {}
}
