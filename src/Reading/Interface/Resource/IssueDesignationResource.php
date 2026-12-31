<?php

declare(strict_types=1);

namespace App\Reading\Interface\Resource;

use App\Reading\Domain\ValueObject\IssueDatePrecision;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What names an issue within its title; all null for a publication without issues',
    type: 'object',
    properties: [
        'date' => new OA\Schema(type: 'string', nullable: true, pattern: '^\d{4}-\d{2}(-\d{2})?$', example: '2026-12-17', description: 'The day, or the month such as 2027-01 when only that is known'),
        'week' => new OA\Schema(type: 'integer', nullable: true, minimum: 1, maximum: 53, description: 'The ISO week'),
        'number' => new OA\Schema(type: 'integer', nullable: true, minimum: 0),
        'year' => new OA\Schema(type: 'integer', nullable: true, description: 'The year of the week or the number, else that of the date'),
        'name' => new OA\Schema(type: 'string', nullable: true, example: 'Den blå lotus', description: 'The name of the story that the issue tells'),
    ],
    required: ['date', 'week', 'number', 'year', 'name'],
    component: 'IssueDesignationResource',
)]
final class IssueDesignationResource extends AbstractResource
{
    /**
     * @param IssueDesignation $source
     *
     * @return array{date: ?string, week: ?int, number: ?int, year: ?int, name: ?string}
     */
    public static function from(mixed $source): array
    {
        return [
            'date' => $source->date?->firstDay->format($source->date->precision === IssueDatePrecision::Day ? 'Y-m-d' : 'Y-m'),
            'week' => $source->week,
            'number' => $source->number,
            'year' => $source->year ?? ($source->date === null ? null : (int) $source->date->firstDay->format('Y')),
            'name' => $source->name,
        ];
    }
}
