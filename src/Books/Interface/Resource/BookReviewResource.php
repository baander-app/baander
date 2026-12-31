<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\BookReview;
use App\Books\Application\Query\BookReviewReason;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A book that an administrator should look at',
    type: 'object',
    properties: [
        'book' => new OA\Schema(ref: BookResource::class),
        'file' => new OA\Schema(
            type: 'object',
            properties: [
                'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                'path' => new OA\Schema(type: 'string', description: 'Below the folder of the library'),
            ],
            required: ['publicId', 'path'],
        ),
        'reason' => new OA\Schema(
            type: 'string',
            enum: [BookReviewReason::class],
            description: '`damaged`, `protected` and `unsupported` files cannot be opened, `no_author` means that nothing names who wrote the book, and `same_edition` that the book `other` has the same title and names the same edition with another text',
        ),
        'other' => new OA\Schema(ref: BookResource::class, nullable: true, description: 'The older book of the same edition, which one can join; null for every other reason'),
    ],
    required: ['book', 'file', 'reason', 'other'],
    component: 'BookReviewResource',
)]
final class BookReviewResource extends AbstractResource
{
    /**
     * @param BookReview $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            'book' => BookResource::from($source->book),
            'file' => ['publicId' => $source->filePublicId, 'path' => $source->path],
            'reason' => $source->reason->value,
            'other' => $source->other === null ? null : BookResource::from($source->other),
        ];
    }
}
