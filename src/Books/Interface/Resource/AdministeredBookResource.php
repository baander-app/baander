<?php

declare(strict_types=1);

namespace App\Books\Interface\Resource;

use App\Books\Application\Query\AdministeredBook;
use App\Books\Domain\ValueObject\BookField;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A book with its files and with what administrators corrected',
    allOf: [
        new OA\Schema(ref: BookResource::class),
        new OA\Schema(
            type: 'object',
            properties: [
                'description' => new OA\Schema(type: 'string', nullable: true, description: 'Plain text, with line breaks'),
                'files' => new OA\Schema(type: 'array', items: new OA\Schema(ref: BookFileResource::class), description: 'The first is the one that members read'),
                'corrected' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'string', enum: [BookField::class]), description: 'The fields that no scan changes any more; the series includes the number'),
            ],
            required: ['description', 'files', 'corrected'],
        ),
    ],
    component: 'AdministeredBookResource',
)]
final class AdministeredBookResource extends AbstractResource
{
    /**
     * @param AdministeredBook $source
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public static function from(mixed $source): array
    {
        return [
            ...BookResource::from($source->summary),
            'description' => $source->summary->facts->description,
            'files' => BookFileResource::collection($source->files) |> array_values(...),
            'corrected' => array_column($source->corrected, 'value'),
        ];
    }
}
