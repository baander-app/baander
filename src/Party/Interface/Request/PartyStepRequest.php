<?php

declare(strict_types=1);

namespace App\Party\Interface\Request;

use OpenApi\Spec as OA;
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
    ],
    required: ['requestId'],
    component: 'PartyStepRequest',
)]
final readonly class PartyStepRequest
{
    public function __construct(
        #[NotBlank]
        #[Uuid]
        public string $requestId = '',
    ) {
    }
}
