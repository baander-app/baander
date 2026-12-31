<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: ['book' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The book whose files, places and marks move')],
    required: ['book'],
    component: 'JoinBooksRequest',
)]
final readonly class JoinBooksRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $book,
    ) {
    }
}
