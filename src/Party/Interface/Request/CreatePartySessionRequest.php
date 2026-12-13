<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\Service\PartyQueueing;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'Starts a party from an item, or from the caller\'s current playback; name exactly one of `item` and `playback`.',
    type: 'object',
    properties: [
        'kind' => new OA\Schema(
            description: 'A watch party plays videos and episodes, a jam songs and albums',
            type: 'string',
            enum: ['watch_party', 'jam'],
            default: '',
        ),
        'item' => new OA\Schema(
            description: 'The first item. The party starts in its ready check; from an album the album\'s songs are queued, and from an episode the series\' following episodes',
            ref: PartyMediaReferenceInput::class,
            nullable: true,
        ),
        'playback' => new OA\Schema(
            description: 'The caller\'s current playback. The party starts playing `current` at `position`, followed by `queue`; what the caller cannot see of `queue` stays out',
            type: 'object',
            nullable: true,
            properties: [
                'current' => new OA\Schema(ref: PartyMediaReferenceInput::class),
                'position' => new OA\Schema(description: 'Seconds into `current`', type: 'number', minimum: 0),
                'queue' => new OA\Schema(
                    type: 'array',
                    items: new OA\Schema(ref: PartyMediaReferenceInput::class),
                    maxItems: PartyQueueing::QUEUE_LIMIT,
                ),
            ],
            required: ['current', 'position'],
            additionalProperties: false,
        ),
        'maxMembers' => new OA\Schema(
            type: 'integer',
            minimum: 2,
            maximum: 50,
            example: 10,
            default: 10,
        ),
        'roomId' => new OA\Schema(
            description: 'The public ID of the caller\'s party room to start the party in; the people the room remembers join it without an invitation. Null starts a party outside any room',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            nullable: true,
        ),
    ],
    required: ['kind'],
    component: 'CreatePartySessionRequest',
)]
#[Assert\Expression('(this.item === null) !== (this.playback === null)', message: 'Name either an item or the current playback.')]
final readonly class CreatePartySessionRequest
{
    /**
     * @param ?array<array-key, mixed> $item
     * @param ?array<array-key, mixed> $playback
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Choice(choices: ['watch_party', 'jam'])]
        public string $kind = '',
        #[PartyMediaReferenceRequirements]
        public ?array $item = null,
        #[Assert\Collection(fields: [
            'current' => [new Assert\NotNull(), new PartyMediaReferenceRequirements()],
            'position' => [new Assert\NotNull(), new Assert\Type('numeric'), new Assert\PositiveOrZero()],
            'queue' => new Assert\Optional([
                new Assert\Type('list'),
                new Assert\Count(max: PartyQueueing::QUEUE_LIMIT),
                new Assert\All([new PartyMediaReferenceRequirements()]),
            ]),
        ])]
        public ?array $playback = null,
        #[Assert\Range(min: 2, max: 50)]
        public int $maxMembers = 10,
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public ?string $roomId = null,
    ) {
    }
}
