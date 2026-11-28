<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Request;

use OpenApi\Spec as OA;

#[OA\Schema(type: 'object', properties: ['enabled' => new OA\Schema(type: 'boolean')], required: ['enabled'], component: 'IntroSettingsRequest')]
final readonly class IntroSettingsRequest
{
    public function __construct(public bool $enabled)
    {
    }
}
