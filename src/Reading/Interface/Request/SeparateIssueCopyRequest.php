<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: ['copy' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The copy that becomes an issue of its own')],
    required: ['copy'],
    component: 'SeparateIssueCopyRequest',
)]
final readonly class SeparateIssueCopyRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $copy,
    ) {
    }
}
