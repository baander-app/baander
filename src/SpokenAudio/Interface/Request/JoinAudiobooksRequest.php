<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: ['audiobook' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'The book whose files move, and which is removed')],
    required: ['audiobook'],
    component: 'JoinAudiobooksRequest',
)]
final readonly class JoinAudiobooksRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $audiobook,
    ) {}
}
