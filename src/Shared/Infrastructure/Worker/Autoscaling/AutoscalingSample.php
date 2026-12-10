<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker\Autoscaling;

use App\Shared\Application\DTO\WorkerAutoscalingProfile;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** The validity rules shared by every queue, resource and pool sample the autoscaler and admission read. */
#[Exclude]
final class AutoscalingSample
{
    /** A reader takes `$now` before a bounded wait, so a sample may be dated this far ahead of it. */
    public const float FUTURE_ALLOWANCE_SECONDS = 0.25;
    public const int MEASUREMENT_BOUND = 3600000000;

    public static function isFresh(float $sampledAt, float $now, WorkerAutoscalingProfile $profile): bool
    {
        return is_finite($sampledAt) && $sampledAt >= 0 && $sampledAt <= $now + self::FUTURE_ALLOWANCE_SECONDS
            && $now - $sampledAt <= $profile->maxSampleAgeMs / 1000;
    }

    public static function isMeasured(?float $value): bool
    {
        return $value !== null && is_finite($value) && $value >= 0 && $value <= self::MEASUREMENT_BOUND;
    }
}
