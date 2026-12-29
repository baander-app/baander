<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\AudiobookReview;
use App\SpokenAudio\Application\Query\AudiobookReviewReason;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A file that cannot be played, or a book whose author nothing names',
    type: 'object',
    properties: [
        'audiobook' => new OA\Schema(ref: AudiobookSummaryResource::class),
        'filePublicId' => new OA\Schema(type: 'string', nullable: true, pattern: PublicId::SCHEMA_PATTERN, description: 'Null when the reason concerns the whole book'),
        'path' => new OA\Schema(type: 'string', description: 'Of the file, or of the first one of the book, below the folder of the library'),
        'reason' => new OA\Schema(type: 'string', enum: [AudiobookReviewReason::class]),
    ],
    required: ['audiobook', 'filePublicId', 'path', 'reason'],
    component: 'AudiobookReviewResource',
)]
final class AudiobookReviewResource extends AbstractResource
{
    /**
     * @param AudiobookReview $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'audiobook' => AudiobookSummaryResource::from($source->book),
            'filePublicId' => $source->filePublicId,
            'path' => $source->path,
            'reason' => $source->reason->value,
        ];
    }
}
