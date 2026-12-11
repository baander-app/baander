<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\BootstrapMemory;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class BootstrapMemoryTest extends TestCase
{
    private const int MIB = 1024 * 1024;

    /** The allocator keeps freed small-allocation pages until the release returns them. */
    #[RunInSeparateProcess]
    public function testTheReleaseReturnsWhatAFreedBootstrapPeakLeftCached(): void
    {
        $peak = [];
        for ($index = 0; $index < 32 * 1024; ++$index) {
            $peak[] = str_repeat('b', 1000);
        }
        unset($peak);
        $cached = self::residentBytes();

        BootstrapMemory::release();

        self::assertGreaterThan(16 * self::MIB, $cached - self::residentBytes());
    }

    private static function residentBytes(): int
    {
        $status = file_get_contents('/proc/self/status');
        self::assertIsString($status);
        self::assertSame(1, preg_match('/^VmRSS:\s+(\d+) kB$/m', $status, $match));

        return (int) $match[1] * 1024;
    }
}
