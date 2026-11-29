<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Resource;

use OpenApi\Spec as OA;

#[OA\Schema(type: 'object', properties: [
    'publicId' => new OA\Schema(type: 'string'),
    'devicePublicId' => new OA\Schema(type: 'string'),
    'outputKey' => new OA\Schema(type: 'string'),
    'label' => new OA\Schema(type: 'string'),
    'profilePublicId' => new OA\Schema(type: 'string'),
    'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
    'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
], required: ['publicId', 'devicePublicId', 'outputKey', 'label', 'profilePublicId', 'createdAt', 'updatedAt'], component: 'EqOutputAssignmentResource')]
final class EqOutputAssignmentResource {}
