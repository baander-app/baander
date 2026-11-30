<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'revision' => new OA\Schema(
            type: 'integer',
            minimum: 1
        ),
        'movieIds' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                pattern: PublicId::SCHEMA_PATTERN
            )
        ),
    ],
    required: [
        'revision',
        'movieIds'
    ],
    component: 'ReorderPersonalMovieCollectionRequest'
)]
final readonly class ReorderPersonalMovieCollectionRequest
{
    /** @param list<string> $movieIds */
    public function __construct(
        #[Assert\Positive]
        public int $revision,
        #[Assert\All([new Assert\Type('string'), new Assert\Regex(PublicId::REGEX)])]
        #[Assert\Unique]
        public array $movieIds,
    ) {
    }
}
