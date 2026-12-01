<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

#[OA\Schema(
    type: 'object',
    properties: [
        'videoPublicId' => new OA\Schema(
            description: 'The Video of the disc title whose disc menu opens',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
            example: '0123456789abABCD_-xyz',
            default: '',
        ),
    ],
    required: ['videoPublicId'],
    component: 'CreateDiscMenuRequest',
)]
final readonly class CreateDiscMenuRequest
{
    public function __construct(
        #[NotBlank(message: 'Video ID is required.')]
        #[Length(exactly: PublicId::LENGTH)]
        #[Regex(pattern: PublicId::REGEX)]
        public string $videoPublicId = '',
    ) {
    }
}
