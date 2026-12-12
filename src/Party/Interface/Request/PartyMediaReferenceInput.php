<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\DTO\PartyMediaReference;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;

/** A media reference in a party request body, as PartyMediaReferenceRequirements accepts it. */
#[OA\Schema(
    description: 'A video, episode, song or album the caller can see in their own libraries, by its public ID. A watch party plays videos and episodes, a jam songs and albums; an album stands for its songs by disc and track number.',
    type: 'object',
    properties: [
        'type' => new OA\Schema(type: 'string', enum: ['video', 'episode', 'song', 'album']),
        'id' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'videoId' => new OA\Schema(
            description: 'For an episode, the public ID of the video file to play; without it the episode\'s first available file plays',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
    ],
    required: ['type', 'id'],
    additionalProperties: false,
    component: 'PartyMediaReference',
)]
final class PartyMediaReferenceInput
{
    /** @param array<array-key, mixed> $input a reference PartyMediaReferenceRequirements accepted */
    public static function reference(array $input): PartyMediaReference
    {
        $videoId = $input['videoId'] ?? null;

        return PartyMediaReference::fromInput(
            (string) $input['type'],
            (string) $input['id'],
            is_string($videoId) ? $videoId : null,
        );
    }
}
