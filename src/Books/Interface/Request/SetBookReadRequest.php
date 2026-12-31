<?php

declare(strict_types=1);

namespace App\Books\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: ['read' => new OA\Schema(type: 'boolean', description: 'False removes the mark and the place')],
    required: ['read'],
    component: 'SetBookReadRequest',
)]
final readonly class SetBookReadRequest
{
    public function __construct(public bool $read)
    {
    }
}
