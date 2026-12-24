<?php

declare(strict_types=1);

namespace App\QoL\Interface\Resource;

use App\QoL\Application\Port\QoLAdminPortInterface;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

/**
 * The stream governor's status in every web server worker.
 *
 * @phpstan-import-type StatusReport from QoLAdminPortInterface
 */
#[OA\Schema(
    type: 'object',
    properties: [
        'workers' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'worker_id' => new OA\Schema(type: 'integer'),
                    'state' => new OA\Schema(type: 'string', enum: ['learning', 'active']),
                    'profile' => new OA\Schema(type: 'string', enum: ['conservative', 'balanced', 'aggressive']),
                    'active_streams' => new OA\Schema(type: 'integer'),
                    'sample_count' => new OA\Schema(type: 'integer'),
                    'model_ready' => new OA\Schema(type: 'boolean'),
                    'budget_cap' => new OA\Schema(type: 'number'),
                ],
                required: ['worker_id', 'state', 'profile', 'active_streams', 'sample_count', 'model_ready', 'budget_cap'],
            ),
        ),
        'total' => new OA\Schema(
            type: 'object',
            properties: ['active_streams' => new OA\Schema(type: 'integer')],
            required: ['active_streams'],
        ),
        'missing_workers' => new OA\Schema(
            description: 'Workers that did not answer',
            type: 'array',
            items: new OA\Schema(type: 'integer'),
        ),
        'worker_errors' => new OA\Schema(
            description: 'Workers whose call failed',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'worker_id' => new OA\Schema(type: 'integer'),
                    'error' => new OA\Schema(type: 'string'),
                ],
                required: ['worker_id', 'error'],
            ),
        ),
    ],
    required: ['workers', 'total', 'missing_workers', 'worker_errors'],
    component: 'QoLStatusResource',
)]
final class QoLStatusResource extends AbstractResource
{
    /** @return StatusReport */
    public static function from(mixed $source): array
    {
        /** @var StatusReport $source */
        return $source;
    }
}
