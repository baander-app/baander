<?php

declare(strict_types=1);

namespace App\Download\Interface\Resource;

use App\Download\Application\DTO\DownloadEstimateAnswer;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A download\'s estimated size. The Original, the bitrate mode and the size mode are computed at once and carry no `id`. A quality level is measured by sample encodes on a media worker: `queued` while it waits for a download slot, at `queuePosition`; `running` with `progressPercent`; then `ready` with the size and the VMAF scores of its samples, or `failed` or `cancelled` with a `reason`. A newer estimate request by the same member cancels a pending one (`reason` `member`). VMAF scores of different models do not compare.',
    type: 'object',
    properties: [
        'id' => new OA\Schema(description: 'The measured estimate\'s public ID, which its own route reads; null for a computed size', type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN, nullable: true),
        'state' => new OA\Schema(type: 'string', enum: DownloadEstimateResource::STATES),
        'estimatedBytes' => new OA\Schema(description: 'The predicted file size; the target for the size mode, which the file does not exceed by more than 2%', type: 'integer', format: 'int64', nullable: true),
        'quality' => new OA\Schema(
            description: 'The perceptual quality the measured samples scored, frame by frame',
            type: 'object',
            properties: [
                'model' => new OA\Schema(description: 'The VMAF model, picked by the device\'s screen class', type: 'string', enum: DownloadEstimateResource::MODELS),
                'meanScore' => new OA\Schema(type: 'number', format: 'float', maximum: 100, minimum: 0),
                'lowScore' => new OA\Schema(description: 'The 5th percentile of the scored frames', type: 'number', format: 'float', maximum: 100, minimum: 0),
                'samples' => new OA\Schema(type: 'integer'),
                'basis' => new OA\Schema(
                    description: '`sdr`: the SDR file against its source, an HDR source tone-mapped as the download tone-maps it. `sdr_approximation`: an HDR file and its source, both tone-mapped to SDR the same way, since the models are trained on SDR',
                    type: 'string',
                    enum: DownloadEstimateResource::BASES,
                ),
            ],
            required: ['model', 'meanScore', 'lowScore', 'samples', 'basis'],
            nullable: true,
        ),
        'queuePosition' => new OA\Schema(description: 'How many estimates a media worker takes before this queued one, itself included', type: 'integer', minimum: 1, nullable: true),
        'progressPercent' => new OA\Schema(type: 'integer', maximum: 100, minimum: 0),
        'reason' => new OA\Schema(type: 'string', enum: DownloadEstimateResource::REASONS, nullable: true),
    ],
    required: ['id', 'state', 'estimatedBytes', 'quality', 'queuePosition', 'progressPercent', 'reason'],
    component: 'DownloadEstimateResource',
)]
final class DownloadEstimateResource extends AbstractResource
{
    public const array STATES = ['queued', 'running', 'ready', 'failed', 'cancelled'];

    public const array MODELS = ['vmaf_v1.0.16_5d0h', 'vmaf_v1.0.16_3d0h', 'vmaf_v1.0.16_1d5h_2160'];

    public const array BASES = ['sdr', 'sdr_approximation'];

    public const array REASONS = [
        'source_unavailable',
        'source_changed',
        'encoder_unavailable',
        'server_storage_full',
        'encode_failed',
        'run_time_exceeded',
        'target_exceeded',
        'member',
        'account_departed',
        'permission_revoked',
        'access_revoked',
        'admin',
    ];

    /** @return array{id: ?string, state: string, estimatedBytes: ?int, quality: ?array{model: string, meanScore: float, lowScore: float, samples: int, basis: string}, queuePosition: ?int, progressPercent: int, reason: ?string} */
    public static function from(mixed $source): array
    {
        if (!$source instanceof DownloadEstimateAnswer) {
            throw new \InvalidArgumentException('Expected a DownloadEstimateAnswer.');
        }
        $quality = $source->quality;

        return [
            'id' => $source->estimate?->toString(),
            'state' => $source->state->value,
            'estimatedBytes' => $source->estimatedBytes,
            'quality' => $quality === null ? null : [
                'model' => $quality->model,
                'meanScore' => $quality->meanScore,
                'lowScore' => $quality->lowScore,
                'samples' => $quality->samples,
                'basis' => $quality->basis->value,
            ],
            'queuePosition' => $source->queuePosition,
            'progressPercent' => $source->progressPercent,
            'reason' => $source->reason?->value,
        ];
    }
}
