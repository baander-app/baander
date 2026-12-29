<?php

declare(strict_types=1);

namespace App\Session\Interface\Request;

use App\Session\Interface\Resource\PlaybackMediaResource;
use App\Session\Interface\Validator\PlaybackMediaSelection;
use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'requestId' => new OA\Schema(type: 'string'),
        'expectedRevision' => new OA\Schema(type: 'integer', minimum: 0),
        'targetIncarnationId' => new OA\Schema(type: 'string'),
        'media' => new OA\Schema(
            description: 'What the target starts. Without it the target takes over what the session holds. The session names the new title only once the target has started it, so a refused transfer leaves it as it was.',
            type: 'object',
            nullable: true,
            allOf: [new OA\Schema(ref: PlaybackMediaResource::class)],
            default: null,
        ),
        'queue' => new OA\Schema(
            description: 'The queue that comes with the media. Without it the session keeps its own.',
            type: 'array',
            nullable: true,
            items: new OA\Schema(
                type: 'string',
                minLength: PublicId::LENGTH,
                maxLength: PublicId::LENGTH,
                pattern: PublicId::SCHEMA_PATTERN,
            ),
            maxItems: ControlPlaybackRequest::MAX_QUEUE,
            default: null,
        ),
        'currentTrackIndex' => new OA\Schema(
            description: 'The place of the media in the queue.',
            type: 'integer',
            nullable: true,
            minimum: 0,
            default: null,
        ),
        'position' => new OA\Schema(
            description: 'Where the media begins, in seconds.',
            type: 'number',
            format: 'float',
            nullable: true,
            minimum: 0,
            default: null,
        ),
        'rate' => new OA\Schema(
            description: 'How fast the media plays, for a book or an episode, in steps of 0.05. Without it the item that the session holds keeps its rate, and another one plays at 1.',
            type: 'number',
            format: 'float',
            nullable: true,
            minimum: 0.5,
            maximum: 3,
            default: null,
        ),
        'desiredState' => new OA\Schema(
            description: 'Whether the media plays or waits at its position. It plays without this member.',
            type: 'string',
            nullable: true,
            enum: ['playing', 'paused', null],
            default: null,
        ),
    ],
    required: ['requestId', 'expectedRevision', 'targetIncarnationId'],
    component: 'TransferPlaybackRequest',
)]
final readonly class TransferPlaybackRequest
{
    /**
     * @param array{kind:string,publicId:string,viewing?:array{titleKind:string,titleId:string}}|null $media
     * @param list<string>|null $queue
     */
    public function __construct(
        #[Assert\Uuid]
        public string $requestId,
        #[Assert\PositiveOrZero]
        public int $expectedRevision,
        #[Assert\Uuid]
        public string $targetIncarnationId,
        #[PlaybackMediaSelection]
        public ?array $media = null,
        #[Assert\Type('list')]
        #[Assert\Count(max: ControlPlaybackRequest::MAX_QUEUE)]
        #[Assert\All(constraints: [new Assert\Regex(pattern: PublicId::REGEX)])]
        public ?array $queue = null,
        #[Assert\PositiveOrZero]
        public ?int $currentTrackIndex = null,
        #[Assert\PositiveOrZero]
        public ?float $position = null,
        #[Assert\Choice(choices: ['playing', 'paused'])]
        public ?string $desiredState = null,
        #[Assert\Range(min: 0.5, max: 3)]
        public ?float $rate = null,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn(mixed $value): bool => $value !== null);
    }
}
