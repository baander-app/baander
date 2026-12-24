<?php

declare(strict_types=1);

namespace App\Tests\Unit\Radio\Domain\ValueObject;

use App\Radio\Domain\ValueObject\SyncConfig;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyncConfigTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function schedules(): iterable
    {
        yield 'the schedule passed since the last sync' => ['0 */6 * * *', '2026-12-24T11:59:00Z', true];
        yield 'synced after the schedule last came due' => ['0 */6 * * *', '2026-12-24T12:01:00Z', false];
        yield 'never synced' => ['0 */6 * * *', null, true];
        yield 'no schedule' => [null, null, false];
        yield 'a schedule that is not a cron expression' => ['nightly', null, false];
    }

    #[DataProvider('schedules')]
    public function testASyncIsDueOnceItsScheduleHasPassedSinceTheLastOne(?string $schedule, ?string $lastSyncedAt, bool $due): void
    {
        $config = new SyncConfig('https://radio.baander.app', $schedule);

        self::assertSame($due, $config->isDue(
            $lastSyncedAt === null ? null : new DateTimeImmutable($lastSyncedAt),
            new DateTimeImmutable('2026-12-24T13:07:00Z'),
        ));
    }
}
