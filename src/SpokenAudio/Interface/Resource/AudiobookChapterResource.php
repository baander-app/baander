<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A chapter, with times from the beginning of the book',
    type: 'object',
    properties: [
        'title' => new OA\Schema(type: 'string', nullable: true, description: 'Null when nothing names the chapter'),
        'startMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
        'endMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0),
    ],
    required: ['title', 'startMs', 'endMs'],
    component: 'AudiobookChapterResource',
)]
final class AudiobookChapterResource extends AbstractResource
{
    /**
     * @param Chapter $source
     *
     * @return array{title: ?string, startMs: int, endMs: int}
     */
    public static function from(mixed $source): array
    {
        return ['title' => $source->title, 'startMs' => $source->start, 'endMs' => $source->end];
    }
}
