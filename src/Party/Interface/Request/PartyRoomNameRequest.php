<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\Command\CreatePartyRoomCommand;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'A party room\'s name; surrounding whitespace is dropped',
    type: 'object',
    properties: [
        'name' => new OA\Schema(type: 'string', minLength: 1, maxLength: CreatePartyRoomCommand::MAX_NAME_LENGTH),
    ],
    required: ['name'],
    component: 'PartyRoomNameRequest',
)]
final readonly class PartyRoomNameRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: CreatePartyRoomCommand::MAX_NAME_LENGTH, normalizer: 'trim')]
        public string $name = '',
    ) {
    }
}
