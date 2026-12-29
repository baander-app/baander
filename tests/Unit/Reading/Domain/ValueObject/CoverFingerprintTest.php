<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reading\Domain\ValueObject;

use App\Reading\Domain\ValueObject\CoverFingerprint;
use PHPUnit\Framework\TestCase;

final class CoverFingerprintTest extends TestCase
{
    public function testEachBitTellsWhetherACellIsBrighterThanItsRightNeighbour(): void
    {
        $falling = self::rows(range(170, 10, -10));
        $rising = self::rows(range(10, 170, 10));

        self::assertSame(str_repeat('f', 64), CoverFingerprint::fromBrightness($falling)->toString());
        self::assertSame(str_repeat('0', 64), CoverFingerprint::fromBrightness($rising)->toString());
        self::assertSame(256, CoverFingerprint::fromBrightness($falling)->distance(CoverFingerprint::fromBrightness($rising)));
    }

    /**
     * @param list<int> $row
     *
     * @return list<int> sixteen times the row
     */
    private static function rows(array $row): array
    {
        return array_fill(0, 16, $row) |> (static fn (array $rows): array => array_merge(...$rows));
    }

    public function testCoversThatDifferInAtMost48BitsAreTheSame(): void
    {
        $cover = CoverFingerprint::fromString(str_repeat('0', 64));

        self::assertTrue($cover->shows(CoverFingerprint::fromString(str_repeat('f', 12) . str_repeat('0', 52))));
        self::assertFalse($cover->shows(CoverFingerprint::fromString(str_repeat('f', 12) . '1' . str_repeat('0', 51))));
    }
}
