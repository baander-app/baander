<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application\Service;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Service\DeletionInParts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class DeletionInPartsTest extends TestCase
{
    public function testAPartFollowsFromTheTimeOfTheOneBefore(): void
    {
        [$asked, $pauses] = $this->parts([0.004, 0.009, 0.015, 0.05, 0.03, 0.4, 0.002]);

        self::assertSame([10, 20, 40, 40, 20, 10, 10], $asked);
        self::assertSame([0.005, 0.009, 0.015, 0.05, 0.03, 0.1, 0.005], $pauses, 'The last is the one after which nothing was left.');
    }

    public function testAPartHasAnUpperBound(): void
    {
        self::assertSame([10, 20, 40, 80, 160, 320, 500, 500], $this->parts(array_fill(0, 8, 0.0))[0]);
    }

    /**
     * @param list<float> $took the seconds of each part
     *
     * @return array{list<int>, list<float>} what each part was asked for, and the pauses
     */
    private function parts(array $took): array
    {
        $clock = new MockClock('2027-01-01 20:00:00');
        $asked = $pauses = [];
        $sleeper = $this->createStub(SleeperInterface::class);
        $sleeper->method('sleep')->willReturnCallback(static function (float $seconds) use (&$pauses): void {
            $pauses[] = round($seconds, 3);
        });

        new DeletionInParts($sleeper, $clock)->run(static function (int $most) use ($clock, $took, &$asked): bool {
            $clock->sleep($took[count($asked)]);
            $asked[] = $most;

            return count($asked) < count($took);
        });

        return [$asked, $pauses];
    }
}
