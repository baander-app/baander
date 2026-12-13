<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyItemDisplay;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An item of a party as every member sees it, whichever libraries they can see: what it showed when it was added.',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier of the item',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'mediaKind' => new OA\Schema(description: 'A video in a watch party, a song in a jam', type: 'string', enum: ['video', 'song']),
        'state' => new OA\Schema(description: 'Waiting in the queue, played or skipped; the current item stays `queued` until it ends', type: 'string', enum: ['queued', 'played', 'skipped']),
        'current' => new OA\Schema(description: 'Whether the party\'s timeline stands on the item', type: 'boolean'),
        'title' => new OA\Schema(type: 'string'),
        'subtitle' => new OA\Schema(description: 'The song\'s artist, or the series an episode belongs to', type: 'string', nullable: true),
        'artworkUrl' => new OA\Schema(
            description: 'Where the item\'s artwork loads from: the party\'s artwork route for a song\'s album cover or a video\'s imported artwork, which members read whatever libraries they can see, or a provider\'s poster or still; null without artwork',
            type: 'string',
            nullable: true,
        ),
    ],
    component: 'PartyItemResource',
)]
final class PartyItemResource extends AbstractResource
{
    /** Takes the item and its party's public ID, as a pair. */
    public static function from(mixed $source): array
    {
        assert(is_array($source) && $source[0] instanceof PartyItemDisplay && $source[1] instanceof PublicId);
        [$item, $party] = $source;

        return [
            'publicId' => $item->publicId->toString(),
            'mediaKind' => $item->mediaKind->value,
            'state' => $item->state->value,
            'current' => $item->current,
            'title' => $item->title,
            'subtitle' => $item->subtitle,
            'artworkUrl' => $item->artworkServed
                ? '/api/party/sessions/' . $party->toString() . '/items/' . $item->publicId->toString() . '/artwork'
                : $item->artworkUrl,
        ];
    }
}
