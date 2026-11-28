<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Dto;

use App\Catalog\Application\Dto\ViewingTimestamp;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ViewingTimestampTest extends TestCase
{
    public function testDatabaseTextAndImmutableInstantsKeepMicrosecondsInUtc(): void
    {
        $text = '2026-11-28 13:02:03.123456+02:00';
        self::assertSame('2026-11-28T11:02:03.123456Z', ViewingTimestamp::format($text));
        self::assertSame('2026-11-28T11:02:03.123456Z', ViewingTimestamp::format(new DateTimeImmutable($text)));
    }

    public function testExpiryPreservesTheFractionalBoundary(): void
    {
        $played = new DateTimeImmutable('2026-11-28T13:02:03.123456+02:00');
        $expires = $played->modify('+30 days');
        self::assertSame('2026-12-28T11:02:03.123456Z', ViewingTimestamp::format($expires));
        self::assertLessThan(ViewingTimestamp::format($expires), ViewingTimestamp::format($expires->modify('-1 microsecond')));
    }
}
