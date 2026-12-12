<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\Command\PartyInput;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Length;

#[OA\Schema(
    type: 'object',
    properties: [
        'deviceId' => new OA\Schema(
            description: 'The joining player\'s ID, which becomes the member\'s following device; a member who joins again from another device moves there. Leave it out to keep the device they follow on.',
            type: 'string',
            maxLength: PartyInput::MAX_DEVICE_LENGTH,
            minLength: 1,
            nullable: true,
            default: null,
        ),
    ],
    component: 'JoinPartySessionRequest',
)]
final readonly class JoinPartySessionRequest
{
    public function __construct(
        #[Length(min: 1, max: PartyInput::MAX_DEVICE_LENGTH)]
        public ?string $deviceId = null,
    ) {
    }
}
