<?php

declare(strict_types=1);

namespace App\QoL\Interface\Resource;

use App\QoL\Application\Port\QoLAdminPortInterface;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

/**
 * The active streams of every web server worker, with what each is predicted to cost.
 *
 * @phpstan-import-type StreamsReport from QoLAdminPortInterface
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
                    'active_streams' => new OA\Schema(type: 'integer'),
                    'streams' => new OA\Schema(
                        type: 'array',
                        items: new OA\Schema(
                            type: 'object',
                            properties: [
                                'job_id' => new OA\Schema(description: 'Public ID of the transcode job', type: 'string'),
                                'quality_tier' => new OA\Schema(type: 'string'),
                                'predicted_cost' => new OA\Schema(type: 'number'),
                            ],
                            required: ['job_id', 'quality_tier', 'predicted_cost'],
                        ),
                    ),
                ],
                required: ['worker_id', 'active_streams', 'streams'],
            ),
        ),
        'total' => new OA\Schema(
            type: 'object',
            properties: [
                'active_streams' => new OA\Schema(type: 'integer'),
                'predicted_cost' => new OA\Schema(type: 'number'),
            ],
            required: ['active_streams', 'predicted_cost'],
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
    component: 'QoLStreamsResource',
)]
final class QoLStreamsResource extends AbstractResource
{
    /** @return StreamsReport */
    public static function from(mixed $source): array
    {
        /** @var StreamsReport $source */
        return $source;
    }
}
