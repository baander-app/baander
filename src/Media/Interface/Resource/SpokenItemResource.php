<?php

declare(strict_types=1);

namespace App\Media\Interface\Resource;

use App\Media\Application\DTO\SpokenChapter;
use App\Media\Application\DTO\SpokenItem;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string'),
        'title' => new OA\Schema(type: 'string'),
        'byline' => new OA\Schema(description: 'The authors of a book, or the show of an episode', type: 'string', nullable: true),
        'coverUrl' => new OA\Schema(type: 'string', nullable: true),
        'duration' => new OA\Schema(description: 'Seconds of all files together', type: 'number', minimum: 0),
        'files' => new OA\Schema(
            description: 'In playing order. A time in the item lies in the last file that starts at or before it, so the end of a file is the beginning of the next one',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'publicId' => new OA\Schema(description: 'Asks `/api/stream/delivery` for the file with the kind `spoken`', type: 'string'),
                    'start' => new OA\Schema(description: 'Seconds from the beginning of the item', type: 'number', minimum: 0),
                    'duration' => new OA\Schema(type: 'number', minimum: 0),
                ],
                required: ['publicId', 'start', 'duration'],
            ),
            minItems: 1,
        ),
        'chapters' => new OA\Schema(
            description: 'In the order of time, with seconds from the beginning of the item. Empty for an item without chapters',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'title' => new OA\Schema(description: 'Null when nothing names the chapter', type: 'string', nullable: true),
                    'start' => new OA\Schema(type: 'number', minimum: 0),
                    'end' => new OA\Schema(type: 'number', minimum: 0),
                ],
                required: ['title', 'start', 'end'],
            ),
        ),
    ],
    required: ['publicId', 'title', 'byline', 'coverUrl', 'duration', 'files', 'chapters'],
    component: 'SpokenItemResource',
)]
final class SpokenItemResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        if (!$source instanceof SpokenItem) {
            throw new \InvalidArgumentException('Expected a spoken item.');
        }
        $files = [];
        $startMs = 0;
        foreach ($source->files as $file) {
            $files[] = ['publicId' => $file->publicId->toString(), 'start' => $startMs / 1000, 'duration' => $file->lengthMs / 1000];
            $startMs += $file->lengthMs;
        }

        return [
            'publicId' => $source->publicId->toString(),
            'title' => $source->title,
            'byline' => $source->byline,
            'coverUrl' => $source->cover === null ? null : '/api/images/' . $source->cover->toString() . '/file',
            'duration' => $startMs / 1000,
            'files' => $files,
            'chapters' => array_map(static fn (SpokenChapter $chapter): array => [
                'title' => $chapter->title,
                'start' => $chapter->startMs / 1000,
                'end' => $chapter->endMs / 1000,
            ], $source->chapters),
        ];
    }
}
