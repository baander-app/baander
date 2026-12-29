<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: ['issue' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The issue whose copies and reading positions move')],
    required: ['issue'],
    component: 'JoinIssuesRequest',
)]
final readonly class JoinIssuesRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $issue,
    ) {
    }
}
