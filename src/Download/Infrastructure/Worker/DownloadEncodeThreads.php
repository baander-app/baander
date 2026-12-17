<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;

/**
 * The threads a download's video command gives each of its decoder, filter graph and encoder.
 *
 * CFS weighs a thread at niceness 19 at 15 against 110 for a live encode's thread at niceness 10, so
 * downloads at their encoders' default thread counts, a thread or more per CPU each, outweigh a live
 * encode on every CPU they share with it. The downloads the slot setting admits keep together to half
 * the host's online CPUs, and each keeps at least one thread. Niceness does not separate SMT
 * siblings: a live thread beside a download thread on one physical core still shares that core.
 */
final readonly class DownloadEncodeThreads
{
    public function __construct(
        private SystemSettingsPortInterface $settings,
        private DeploymentProfile $profile,
        private ?int $cpus = null,
    ) {
    }

    public function perCommand(): int
    {
        $slots = min(max(1, (int) $this->settings->get(DownloadSettingDefinitions::SLOTS)), max(1, $this->profile->videoEncoderSlots));

        return max(1, intdiv($this->cpus ?? self::onlineCpus(), 2 * $slots));
    }

    private static function onlineCpus(): int
    {
        return max(1, (int) posix_sysconf(POSIX_SC_NPROCESSORS_ONLN));
    }
}
