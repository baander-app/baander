<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use App\Party\Application\Command\SavePartyRecapAsPlaylistCommand;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(
            description: 'The new playlist\'s name',
            type: 'string',
            maxLength: SavePartyRecapAsPlaylistCommand::NAME_LENGTH,
            minLength: 1,
            example: 'Friday jam',
            default: '',
        ),
    ],
    required: ['name'],
    component: 'SavePartyRecapRequest',
)]
final readonly class SavePartyRecapRequest
{
    public function __construct(
        #[NotBlank]
        #[Length(max: SavePartyRecapAsPlaylistCommand::NAME_LENGTH)]
        public string $name = '',
    ) {
    }
}
