<?php

declare(strict_types=1);

namespace App\Media\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'id' => new OA\Schema(type: 'string', description: 'Grant identifier used for renewal and revocation.'),
        'token' => new OA\Schema(type: 'string', description: 'Opaque media delivery token; returned only when issued.'),
        'renewalToken' => new OA\Schema(type: 'string', description: 'Narrow receiver renewal credential; returned only when issued.'),
        'url' => new OA\Schema(type: 'string', description: 'Relative receiver media URL; returned when issued. For a spoken item the receiver adds `file`, the public ID of one of its files.'),
        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'mediaKind' => new OA\Schema(type: 'string', enum: ['song', 'video', 'spoken']),
        'mediaPublicId' => new OA\Schema(type: 'string'),
        'destinationId' => new OA\Schema(type: 'string'),
        'delivery' => new OA\Schema(type: 'object'),
    ],
    required: ['id', 'expiresAt', 'mediaKind', 'mediaPublicId', 'destinationId', 'delivery'],
)]
final class ReceiverGrantResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        if (!is_array($source)) {
            throw new \InvalidArgumentException('Expected a receiver grant array.');
        }

        return $source;
    }
}
