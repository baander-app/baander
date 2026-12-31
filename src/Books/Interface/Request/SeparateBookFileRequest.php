<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: ['file' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The file that becomes a book of its own')],
    required: ['file'],
    component: 'SeparateBookFileRequest',
)]
final readonly class SeparateBookFileRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $file,
    ) {
    }
}
