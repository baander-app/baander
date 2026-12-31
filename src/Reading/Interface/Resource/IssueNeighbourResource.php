<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Application\Query\IssueNeighbour;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An issue beside another one of its title',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'kind' => new OA\Schema(type: 'string', enum: ['magazine', 'comic']),
        'designation' => new OA\Schema(ref: IssueDesignationResource::class),
    ],
    required: ['publicId', 'kind', 'designation'],
    component: 'IssueNeighbourResource',
)]
final class IssueNeighbourResource extends AbstractResource
{
    /**
     * @param IssueNeighbour $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'publicId' => $source->publicId,
            'kind' => $source->kind->value,
            'designation' => IssueDesignationResource::from($source->designation),
        ];
    }
}
