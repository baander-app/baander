<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'files' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
            minItems: 1,
            description: 'The files of the book that become a book of their own',
        ),
    ],
    required: ['files'],
    component: 'SplitAudiobookRequest',
)]
final readonly class SplitAudiobookRequest
{
    /** @param list<string> $files */
    public function __construct(
        #[Assert\Count(min: 1)]
        #[Assert\All([new Assert\Type('string'), new Assert\Regex(pattern: PublicId::REGEX)])]
        public array $files,
    ) {}
}
