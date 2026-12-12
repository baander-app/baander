<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Uuid;

#[OA\Schema(
    type: 'object',
    properties: [
        'requestId' => new OA\Schema(
            description: 'A UUID the client picks per command; the same command sent again with it changes nothing and answers with the revision it produced',
            type: 'string',
            format: 'uuid',
            default: '',
        ),
        'action' => new OA\Schema(
            description: 'Play, pause and seek from a member without control step that member out instead; the other actions need control, and the two settings the host',
            type: 'string',
            enum: self::ACTIONS,
            default: '',
        ),
        'position' => new OA\Schema(
            description: 'Seconds from the item\'s start: the seek target, or where play starts',
            type: 'number',
            minimum: 0,
            nullable: true,
            default: null,
        ),
        'enabled' => new OA\Schema(
            description: 'The new value of the setting `set_shared_control` or `set_wait_for_everyone` changes',
            type: 'boolean',
            nullable: true,
            default: null,
        ),
    ],
    required: ['requestId', 'action'],
    component: 'SteerPartyRequest',
)]
final readonly class SteerPartyRequest
{
    public const array ACTIONS = ['play', 'pause', 'seek', 'skip', 'start', 'cancel_countdown', 'set_shared_control', 'set_wait_for_everyone'];

    public function __construct(
        #[NotBlank]
        #[Uuid]
        public string $requestId = '',
        #[NotBlank]
        #[Choice(choices: self::ACTIONS)]
        public string $action = '',
        public ?float $position = null,
        public ?bool $enabled = null,
    ) {
    }
}
