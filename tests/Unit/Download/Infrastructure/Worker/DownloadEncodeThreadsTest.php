<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Infrastructure\Worker;

use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Infrastructure\Worker\DownloadEncodeThreads;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use PHPUnit\Framework\TestCase;

final class DownloadEncodeThreadsTest extends TestCase
{
    public function testTheAdmittedDownloadsShareHalfTheHostsCpus(): void
    {
        self::assertSame(1, self::threads(cpus: 16, downloadSlots: 8, videoSlots: 8));
        self::assertSame(2, self::threads(cpus: 16, downloadSlots: 3, videoSlots: 8));
        self::assertSame(8, self::threads(cpus: 16, downloadSlots: 1, videoSlots: 8), 'A lone download has half the host.');
    }

    public function testASlotSettingAboveTheVideoSlotsCountsTheVideoSlots(): void
    {
        self::assertSame(2, self::threads(cpus: 16, downloadSlots: 20, videoSlots: 4));
    }

    public function testEachDownloadKeepsOneThreadOnAHostWithFewerCpusThanSlots(): void
    {
        self::assertSame(1, self::threads(cpus: 4, downloadSlots: 8, videoSlots: 8));
        self::assertSame(1, self::threads(cpus: 1, downloadSlots: 1, videoSlots: 1));
    }

    public function testADownloadThatRunsAfterItsSlotsWereTurnedOffCountsOneSlot(): void
    {
        self::assertSame(8, self::threads(cpus: 16, downloadSlots: 0, videoSlots: 8));
    }

    private static function threads(int $cpus, int $downloadSlots, int $videoSlots): int
    {
        $settings = new readonly class ($downloadSlots) implements SystemSettingsPortInterface {
            public function __construct(private int $slots)
            {
            }

            public function get(string $key): int
            {
                return $key === DownloadSettingDefinitions::SLOTS ? $this->slots : throw new \LogicException($key . ' is not set here.');
            }
        };

        return new DownloadEncodeThreads($settings, new DeploymentProfile(videoEncoderSlots: $videoSlots), $cpus)->perCommand();
    }
}
