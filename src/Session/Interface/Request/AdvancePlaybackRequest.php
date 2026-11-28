<?php

declare(strict_types=1);

namespace App\Session\Interface\Request;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'requestId' => new OA\Schema(type: 'string', format: 'uuid'),
        'expectedRevision' => new OA\Schema(type: 'integer', minimum: 0),
        'incarnationId' => new OA\Schema(type: 'string', format: 'uuid'),
        'sourceGeneration' => new OA\Schema(type: 'string', format: 'uuid'),
        'action' => new OA\Schema(type: 'string', enum: ['advance', 'cancel']),
        'targetEpisodeId' => new OA\Schema(type: 'string', nullable: true, pattern: PublicId::SCHEMA_PATTERN, default: null),
        'targetVideoId' => new OA\Schema(type: 'string', nullable: true, pattern: PublicId::SCHEMA_PATTERN, default: null),
        'naturalEnd' => new OA\Schema(type: 'boolean', default: false),
    ],
    required: ['requestId', 'expectedRevision', 'incarnationId', 'sourceGeneration', 'action'],
    component: 'AdvancePlaybackRequest',
)]
final readonly class AdvancePlaybackRequest
{
    public function __construct(
        #[Assert\Uuid] public string $requestId,
        #[Assert\PositiveOrZero] public int $expectedRevision,
        #[Assert\Uuid] public string $incarnationId,
        #[Assert\Uuid] public string $sourceGeneration,
        #[Assert\Choice(choices: ['advance', 'cancel'])] public string $action,
        #[Assert\Regex(pattern: PublicId::REGEX)] public ?string $targetEpisodeId = null,
        #[Assert\Regex(pattern: PublicId::REGEX)] public ?string $targetVideoId = null,
        public bool $naturalEnd = false,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn(mixed $value): bool => $value !== null);
    }
}
