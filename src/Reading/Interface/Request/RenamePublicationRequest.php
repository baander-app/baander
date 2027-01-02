<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    description: 'A field left out stays as it is; one of them is needed.',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', minLength: 1),
        'rightToLeft' => new OA\Schema(type: 'boolean', description: 'Whether the title is read from right to left'),
        'language' => new OA\Schema(type: 'string', pattern: '^([a-z]{2})?$', description: 'A code of two letters, which no scan changes afterwards, or an empty text to let the server find the language in the words of the pages'),
    ],
    component: 'RenamePublicationRequest',
)]
final readonly class RenamePublicationRequest
{
    public function __construct(
        #[Assert\NotBlank(allowNull: true, normalizer: 'mb_trim')]
        public ?string $title = null,
        public ?bool $rightToLeft = null,
        public ?string $language = null,
    ) {
    }
}
