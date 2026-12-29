<?php

declare(strict_types=1);

namespace App\Media\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
#[OA\Schema(
    type: 'object',
    properties: [
        'destinationId' => new OA\Schema(type: 'string', description: 'Playback destination public identifier the grant is scoped to.'),
        'mediaKind' => new OA\Schema(type: 'string', enum: ['song', 'video', 'spoken']),
        'mediaPublicId' => new OA\Schema(type: 'string', description: 'Public identifier of the current playback media.'),
        'delivery' => new OA\Schema(type: 'string', enum: ['original', 'rendition', 'hls'], default: 'original'),
        'format' => new OA\Schema(type: 'string', enum: ['mp3', 'aac', 'opus'], nullable: true),
        'bitrate' => new OA\Schema(type: 'integer', minimum: 1, maximum: 512000, nullable: true),
        'qualityTier' => new OA\Schema(type: 'string', nullable: true),
        'audioStreamIndex' => new OA\Schema(type: 'integer', minimum: 0, nullable: true),
        'audioOffsetMs' => new OA\Schema(type: 'integer', minimum: -10000, maximum: 10000, default: 0),
        'selectedSubtitleKey' => new OA\Schema(type: 'string', nullable: true),
        'selectedSubtitleRevision' => new OA\Schema(type: 'string', nullable: true, maxLength: 128),
        'subtitleOffsetMs' => new OA\Schema(type: 'integer', minimum: -10000, maximum: 10000, default: 0),
        'position' => new OA\Schema(type: 'number', minimum: 0, default: 0),
        'status' => new OA\Schema(type: 'string', enum: ['running', 'paused'], default: 'running'),
        'requestId' => new OA\Schema(type: 'string', format: 'uuid', nullable: true),
        'lifetimeSeconds' => new OA\Schema(type: 'integer', minimum: 1, maximum: 3600, default: 300),
    ],
    required: ['destinationId', 'mediaKind', 'mediaPublicId'],
    component: 'CreateReceiverGrantRequest',
)]
final readonly class CreateReceiverGrantRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 21, max: 21)]
        public string $destinationId,
        #[Assert\Choice(choices: ['song', 'video', 'spoken'])]
        public string $mediaKind,
        #[Assert\NotBlank]
        #[Assert\Length(min: 21, max: 21)]
        public string $mediaPublicId,
        #[Assert\Choice(choices: ['original', 'rendition', 'hls'])]
        public string $delivery = 'original',
        #[Assert\Choice(choices: ['mp3', 'aac', 'opus'])]
        public ?string $format = null,
        #[Assert\Positive]
        #[Assert\LessThanOrEqual(512000)]
        public ?int $bitrate = null,
        #[Assert\Length(max: 32)]
        public ?string $qualityTier = null,
        #[Assert\PositiveOrZero]
        public ?int $audioStreamIndex = null,
        #[Assert\Range(min: -10000, max: 10000)]
        public int $audioOffsetMs = 0,
        #[Assert\Regex(pattern: '/^(?:s[0-9]+|x[a-f0-9]{32})$/D')]
        public ?string $selectedSubtitleKey = null,
        #[Assert\Length(max: 128)]
        public ?string $selectedSubtitleRevision = null,
        #[Assert\Range(min: -10000, max: 10000)]
        public int $subtitleOffsetMs = 0,
        #[Assert\PositiveOrZero]
        public float $position = 0.0,
        #[Assert\Choice(choices: ['running', 'paused'])]
        public string $status = 'running',
        #[Assert\Uuid]
        public ?string $requestId = null,
        #[Assert\Range(min: 1, max: 3600)]
        public int $lifetimeSeconds = 300,
    ) {}

    /** @return array<string, mixed> */
    public function deliveryDescriptor(): array
    {
        return match ($this->delivery) {
            'rendition' => array_filter([
                'kind' => 'rendition',
                'format' => $this->format,
                'bitrate' => $this->bitrate,
            ], static fn(mixed $value): bool => $value !== null),
            default => ['kind' => $this->delivery],
        };
    }

    /** @return array<string, mixed> */
    public function startOptions(): array
    {
        return [
            'audioStreamIndex' => $this->audioStreamIndex,
            'audioOffsetMs' => $this->audioOffsetMs,
            'qualityTier' => $this->qualityTier,
            'selectedSubtitleKey' => $this->selectedSubtitleKey,
            'selectedSubtitleRevision' => $this->selectedSubtitleRevision,
            'subtitleOffsetMs' => $this->subtitleOffsetMs,
            'position' => $this->position,
            'status' => $this->status,
        ];
    }
}
