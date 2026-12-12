<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'requestId' => new OA\Schema(
            description: 'A UUID the client picks per command; the same command sent again with it changes nothing and answers with the revision it produced',
            type: 'string',
            format: 'uuid',
            default: '',
        ),
        'index' => new OA\Schema(
            description: 'The item\'s new place among the items waiting in the queue, from 0; a place past the last puts it last',
            type: 'integer',
            minimum: 0,
            default: 0,
        ),
    ],
    required: ['requestId', 'index'],
    component: 'MovePartyItemRequest',
)]
final readonly class MovePartyItemRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $requestId = '',
        #[Assert\PositiveOrZero]
        public int $index = 0,
    ) {
    }
}
