<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(type: 'object', properties: [
    'noIntro' => new OA\Schema(type: 'boolean'),
    'startSeconds' => new OA\Schema(type: 'number', nullable: true, minimum: 0),
    'endSeconds' => new OA\Schema(type: 'number', nullable: true, minimum: 0),
], required: ['noIntro'], component: 'IntroCorrectionRequest')]
final readonly class IntroCorrectionRequest
{
    public function __construct(public bool $noIntro, public ?float $startSeconds = null, public ?float $endSeconds = null)
    {
    }
}
