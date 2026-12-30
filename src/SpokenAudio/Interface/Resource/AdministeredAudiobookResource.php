<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\AudiobookDetail;
use App\SpokenAudio\Domain\ValueObject\BookField;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An audiobook with its files and with what administrators corrected',
    allOf: [
        new OA\Schema(ref: AudiobookSummaryResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'publisher' => new OA\Schema(type: 'string', nullable: true),
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'asin' => new OA\Schema(type: 'string', nullable: true),
                'isbn' => new OA\Schema(type: 'string', nullable: true),
                'chapters' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookChapterResource::class)),
                'files' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookFileResource::class), description: 'In playing order, then those that do not play'),
                'corrected' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string', enum: [BookField::class]), description: 'The fields that no scan changes any more'),
            ],
            required: ['publisher', 'description', 'asin', 'isbn', 'chapters', 'files', 'corrected'],
        ),
    ],
    component: 'AdministeredAudiobookResource',
)]
final class AdministeredAudiobookResource extends AbstractResource
{
    /**
     * @param AudiobookDetail $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            ...AudiobookSummaryResource::from($source->summary),
            'publisher' => $source->summary->facts->publisher,
            'description' => $source->summary->facts->description,
            'asin' => $source->summary->facts->asin,
            'isbn' => $source->summary->facts->isbn,
            'chapters' => AudiobookChapterResource::collection($source->chapters) |> array_values(...),
            'files' => AudiobookFileResource::collection($source->files) |> array_values(...),
            'corrected' => array_column($source->corrected, 'value'),
        ];
    }
}
