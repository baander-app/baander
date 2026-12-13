<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\Command\PartyInput;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

#[OA\Schema(
    type: 'object',
    properties: [
        'deviceId' => new OA\Schema(
            description: 'The reporting player\'s ID; only the member\'s following device renews their presence, and a member without one makes the reporting device theirs',
            type: 'string',
            maxLength: PartyInput::MAX_DEVICE_LENGTH,
            minLength: 1,
            default: '',
        ),
        'itemId' => new OA\Schema(
            description: 'Public ID of the party item the player plays; loaded, ended and buffering count only for the current item',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            default: null,
        ),
        'health' => new OA\Schema(
            description: 'Whether the player is in sync, catching up, buffering, or without a stream because the server refused to start one (`party_no_stream_free`); only buffering holds the party while it waits for everyone',
            type: 'string',
            enum: self::HEALTH,
            default: '',
        ),
        'position' => new OA\Schema(description: 'The player\'s position in the item, in seconds', type: 'number', minimum: 0, nullable: true, default: null),
        'drift' => new OA\Schema(description: 'The player\'s distance from the party\'s position, in seconds; positive when ahead', type: 'number', nullable: true, default: null),
        'loaded' => new OA\Schema(description: 'The player has loaded the item and can start it', type: 'boolean', default: false),
        'ended' => new OA\Schema(description: 'The player reached the end of the item\'s media; ends an item without a catalogue length', type: 'boolean', default: false),
    ],
    required: ['deviceId', 'health'],
    component: 'ReportPartyPlaybackRequest',
)]
final readonly class ReportPartyPlaybackRequest
{
    public const array HEALTH = ['in_sync', 'catching_up', 'buffering', 'no_stream'];

    public function __construct(
        #[NotBlank]
        #[Length(max: PartyInput::MAX_DEVICE_LENGTH)]
        public string $deviceId = '',
        #[Regex(pattern: PublicId::REGEX)]
        public ?string $itemId = null,
        #[NotBlank]
        #[Choice(choices: self::HEALTH)]
        public string $health = '',
        public ?float $position = null,
        public ?float $drift = null,
        public bool $loaded = false,
        public bool $ended = false,
    ) {
    }
}
