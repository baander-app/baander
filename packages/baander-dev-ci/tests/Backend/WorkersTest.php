<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Backend;

use Baander\DevCi\Backend\Coordinator;
use Baander\DevCi\Backend\Workers;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WorkersTest extends TestCase
{
    #[TestWith([16, 62, 6], 'a desktop')]
    #[TestWith([8, 32, 3], 'eight processors')]
    #[TestWith([4, 16, 2], 'a small runner')]
    #[TestWith([1, 1, 2], 'less than the fewest')]
    #[TestWith([64, 256, 8], 'more than the most')]
    #[TestWith([16, 12, 3], 'memory is what is short')]
    public function testTheCountFollowsWhatIsScarcerOnTheMachine(int $processors, int $gigabytes, int $workers): void
    {
        self::assertSame($workers, Workers::forHost($processors, $gigabytes << 30));
    }

    public function testFilesGetNoMoreDatabaseLanesThanTheirTestsAreWorth(): void
    {
        $files = array_map(static fn(int $index): string => sprintf('/srv/baander/tests/Integration/T%02dTest.php', $index), range(1, 12));
        $names = array_map(static fn(string $file): string => substr($file, strlen('/srv/baander/')), $files);
        $stacks = static fn(float $seconds, bool $worthwhile): int => Coordinator::partition($files, [], 6, '/srv/baander', array_fill_keys($names, $seconds), $worthwhile)
            |> count(...);

        self::assertSame(1, $stacks(2.0, true));
        self::assertSame(3, $stacks(10.0, true));
        self::assertSame(6, $stacks(60.0, true));
        self::assertSame(6, $stacks(2.0, false), 'A count that somebody named holds.');
    }

    public function testAFileWithoutAWeightCountsTheMedianWeight(): void
    {
        $weights = ['tests/Integration/KnownTest.php' => 100.0];
        $lanes = Coordinator::partition(['/srv/baander/tests/Integration/NewTest.php', '/srv/baander/tests/Integration/OtherTest.php'], [], 6, '/srv/baander', $weights, true);

        self::assertCount(2, $lanes);
    }
}
