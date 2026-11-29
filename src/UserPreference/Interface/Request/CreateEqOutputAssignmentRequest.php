<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(type: 'object', properties: [
    'devicePublicId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
    'outputKey' => new OA\Schema(type: 'string', minLength: 1, maxLength: 255),
    'label' => new OA\Schema(type: 'string', minLength: 1, maxLength: 255),
    'profilePublicId' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
], required: ['devicePublicId', 'outputKey', 'label', 'profilePublicId'], component: 'CreateEqOutputAssignmentRequest')]
final readonly class CreateEqOutputAssignmentRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $devicePublicId = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(min: 1, max: 255)]
        public string $outputKey = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(min: 1, max: 255)]
        public string $label = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public string $profilePublicId = '',
    ) {}
}
