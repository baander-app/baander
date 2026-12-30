<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\ListenedBookDetail;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An audiobook with its chapters and the files that play, in their order. Its duration is that of these files',
    allOf: [
        new OA\Schema(ref: AudiobookResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'publisher' => new OA\Schema(type: 'string', nullable: true),
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'chapters' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookChapterResource::class)),
                'files' => new OA\Schema(
                    type: 'array',
                    minItems: 1,
                    items: new OA\Schema(
                        type: 'object',
                        properties: [
                            'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
                            'startMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 0, description: 'From the beginning of the book'),
                            'durationMs' => new OA\Schema(type: 'integer', format: 'int64', minimum: 1),
                        ],
                        required: ['publicId', 'startMs', 'durationMs'],
                    ),
                ),
            ],
            required: ['publisher', 'description', 'chapters', 'files'],
        ),
    ],
    component: 'AudiobookDetailResource',
)]
final class AudiobookDetailResource extends AbstractResource
{
    /**
     * @param ListenedBookDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        $files = [];
        $start = 0;
        foreach ($source->timeline->files() as $file => $length) {
            $files[] = ['publicId' => $file, 'startMs' => $start, 'durationMs' => $length];
            $start += $length;
        }

        return [
            ...AudiobookResource::from($source->book),
            'publisher' => $source->book->summary->facts->publisher,
            'description' => $source->book->summary->facts->description,
            'chapters' => AudiobookChapterResource::collection($source->chapters) |> array_values(...),
            'files' => $files,
        ];
    }
}
