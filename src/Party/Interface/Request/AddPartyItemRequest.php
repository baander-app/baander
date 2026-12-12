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
        'item' => new OA\Schema(ref: PartyMediaReferenceInput::class),
    ],
    required: ['requestId', 'item'],
    component: 'AddPartyItemRequest',
)]
final readonly class AddPartyItemRequest
{
    /** @param array<array-key, mixed> $item */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $requestId = '',
        #[Assert\NotNull]
        #[PartyMediaReferenceRequirements]
        public ?array $item = null,
    ) {
    }
}
