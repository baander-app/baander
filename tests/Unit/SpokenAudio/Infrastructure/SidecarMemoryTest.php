<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Infrastructure;

use App\SpokenAudio\Infrastructure\SidecarFiles;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class SidecarMemoryTest extends TestCase
{
    /** What the smallest deployment profiles give a worker. */
    private const string MEMORY = '128M';

    /** The largest `.info.json` that is read. */
    private const int BYTES = 2_097_152;

    /** A crafted file repeats what takes the most memory for its bytes. */
    #[TestWith(['[0]'])]
    #[TestWith(['{"a":0}'])]
    #[TestWith(['[[[[[[[[0]]]]]]]]'])]
    #[TestWith(['0'])]
    #[TestWith(['"ab"'])]
    public function testACraftedFileFitsTheMemoryOfTheSmallestWorker(string $repeated): void
    {
        $child = new Process([PHP_BINARY, '-d', 'memory_limit=' . self::MEMORY, dirname(__DIR__, 3) . '/Fixtures/SpokenAudio/sidecar-memory.php', $repeated, (string) self::BYTES]);
        $child->run();

        self::assertSame([0, 'read'], [$child->getExitCode(), $child->getOutput()], $child->getErrorOutput());
    }

    public function testAFileWithSomeThousandListsIsReadAndOneWithFarMoreIsNot(): void
    {
        $data = static fn (int $lists): array => SidecarFiles::json('{"title": "Pier", "captions": [' . str_repeat('[],', $lists) . '0]}');

        self::assertSame('Pier', $data(20_000)['title'] ?? null);
        self::assertSame([], $data(60_000));
    }
}
