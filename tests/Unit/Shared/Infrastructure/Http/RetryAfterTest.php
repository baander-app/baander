<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Http;

use App\Shared\Infrastructure\Http\RetryAfter;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RetryAfterTest extends TestCase
{
    #[TestWith(['0', 0])]
    #[TestWith([' 120 ', 120])]
    #[TestWith(['99999999999999999999999', PHP_INT_MAX])]
    #[TestWith(['Sun, 15 Nov 2026 12:10:00 GMT', 600])]
    #[TestWith(['Sunday, 15-Nov-26 12:10:00 GMT', 600])]
    #[TestWith(['Sun Nov 15 12:10:00 2026', 600])]
    #[TestWith(['Sun Dec  6 12:00:00 2026', 21 * 86400])]
    #[TestWith(['Sun, 15 Nov 2026 11:59:59 GMT', 0])]
    #[TestWith([null, null])]
    #[TestWith(['', null])]
    #[TestWith(['soon', null])]
    #[TestWith(['-5', null])]
    #[TestWith(['1.5', null])]
    #[TestWith(['tomorrow', null])]
    #[TestWith(['Sun, 15 Nov 2026 12:10:00 +0200', null])]
    public function testReadsSecondsAndEachFormOfADate(?string $header, ?int $seconds): void
    {
        self::assertSame($seconds, RetryAfter::seconds($header, new DateTimeImmutable('2026-11-15T13:00:00+01:00')));
    }

    public function testAWaitUntilADateNeverEndsBeforeIt(): void
    {
        self::assertSame(1, RetryAfter::seconds('Sun, 15 Nov 2026 12:00:01 GMT', new DateTimeImmutable('2026-11-15T12:00:00.400Z')));
    }
}
