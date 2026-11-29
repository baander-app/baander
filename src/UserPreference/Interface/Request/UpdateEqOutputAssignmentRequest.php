<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(type: 'object', properties: [
    'label' => new OA\Schema(type: 'string', nullable: true, minLength: 1, maxLength: 255),
    'profilePublicId' => new OA\Schema(type: 'string', nullable: true, minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
    'outputKey' => new OA\Schema(type: 'string', nullable: true, minLength: 1, maxLength: 255),
], required: [], component: 'UpdateEqOutputAssignmentRequest')]
final readonly class UpdateEqOutputAssignmentRequest
{
    public function __construct(
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(min: 1, max: 255)]
        public ?string $outputKey = null,
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(min: 1, max: 255)]
        public ?string $label = null,
        #[Assert\Regex(pattern: PublicId::REGEX)]
        public ?string $profilePublicId = null,
    ) {}
}
