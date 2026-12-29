<?php

declare(strict_types=1);

namespace App\Reading\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: ['read' => new OA\Schema(type: 'boolean', description: 'False removes the mark and the page')],
    required: ['read'],
    component: 'SetIssueReadRequest',
)]
final readonly class SetIssueReadRequest
{
    public function __construct(public bool $read)
    {
    }
}
