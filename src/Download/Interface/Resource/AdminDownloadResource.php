<?php

declare(strict_types=1);

namespace App\Download\Interface\Resource;

use App\Download\Application\DTO\AdminDownloadView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use DateTimeInterface;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'One download as an administrator sees it. Files already on a device stay on it when the download is discarded.',
    type: 'object',
    properties: [
        'id' => new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'userId' => new OA\Schema(description: 'The holder\'s user public ID; null once the account is gone', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN, nullable: true),
        'userName' => new OA\Schema(description: 'The holder\'s display name; null when `userId` is', type: 'string', nullable: true),
        'video' => new OA\Schema(description: 'The public ID of the video the download is made from; null once the video is deleted', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN, nullable: true),
        'title' => new OA\Schema(description: 'The title the video plays as; null once the video is deleted or plays as nothing', type: 'string', nullable: true),
        'device' => new OA\Schema(description: 'The public ID of the member\'s device the download is for', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        'state' => new OA\Schema(type: 'string', enum: DownloadResource::STATES),
        'reason' => new OA\Schema(description: 'What a queued download waits for, what took a paused one\'s slot, why one failed, or who cancelled it', type: 'string', enum: DownloadResource::REASONS, nullable: true),
        'sizeBytes' => new OA\Schema(description: 'The file\'s bytes while the download is `ready` or `fetched`, the storage a conversion reserves while it is queued, preparing or paused, and 0 once the download ended', type: 'integer', format: 'int64', minimum: 0),
        'ageSeconds' => new OA\Schema(description: 'Whole seconds since the download was created', type: 'integer', minimum: 0),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['id', 'userId', 'userName', 'video', 'title', 'device', 'state', 'reason', 'sizeBytes', 'ageSeconds', 'createdAt'],
    component: 'AdminDownloadResource',
)]
final class AdminDownloadResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        if (!$source instanceof AdminDownloadView) {
            throw new \InvalidArgumentException('Expected an AdminDownloadView.');
        }
        $download = $source->download;
        $state = $download->getState();

        return [
            'id' => $state->publicId->toString(),
            'userId' => $source->holderPublicId?->toString(),
            'userName' => $source->holderName,
            'video' => $source->video?->toString(),
            'title' => $source->title,
            'device' => $state->devicePublicId->toString(),
            'state' => $state->state->value,
            'reason' => $state->reason?->value,
            'sizeBytes' => $source->sizeBytes,
            'ageSeconds' => $source->ageSeconds,
            'createdAt' => $state->createdAt->format(DateTimeInterface::ATOM),
        ];
    }
}
