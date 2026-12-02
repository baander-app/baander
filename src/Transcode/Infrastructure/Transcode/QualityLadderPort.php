<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use App\QoL\Domain\Port\QualityLadderPortInterface;
use App\Transcode\Domain\Service\QualityLadder;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;

/**
 * Primitives-only adapter over the Transcode Domain quality ladder, implementing
 * QoL's quality-ladder contract. It offers the tiers whose frame the worker's last
 * observed encoder takes, or the common frame's tiers before a worker has reported.
 */
final readonly class QualityLadderPort implements QualityLadderPortInterface
{
    public function __construct(private WorkerEncoderCapabilitiesSnapshotStore $snapshots)
    {
    }

    public function defaultTierNames(): array
    {
        return array_map(static fn(QualityTier $tier): string => $tier->name, $this->encodableTiers());
    }

    public function defaultTiers(): array
    {
        return array_map(
            static fn(QualityTier $tier): array => [
                'name' => $tier->name,
                'videoBitrate' => $tier->videoBitrate,
            ],
            $this->encodableTiers(),
        );
    }

    /** @return list<QualityTier> */
    private function encodableTiers(): array
    {
        $profile = $this->snapshots->read()?->profile;

        return array_values(array_filter(
            QualityLadder::defaultTiers(),
            static fn(QualityTier $tier): bool => EncoderProfile::workerEncodes($profile, $tier->width, $tier->height),
        ));
    }
}
