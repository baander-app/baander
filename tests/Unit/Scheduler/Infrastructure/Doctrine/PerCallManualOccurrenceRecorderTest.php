<?php

declare(strict_types=1);

namespace App\Tests\Unit\Scheduler\Infrastructure\Doctrine;

use App\Scheduler\Application\Exception\ManualOccurrencesBusy;
use App\Scheduler\Infrastructure\Doctrine\PerCallManualOccurrenceRecorder;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;

final class PerCallManualOccurrenceRecorderTest extends TestCase
{
    public function testARequestThatWaitsTooLongForEarlierOnesMayBeSentAgain(): void
    {
        $failures = [];
        Coroutine\run(static function () use (&$failures): void {
            $recorder = new PerCallManualOccurrenceRecorder(static function (): never {
                Coroutine::sleep(0.2);

                throw new RuntimeException('The database does not answer.');
            }, waitSeconds: 0.05);
            foreach (range(1, 2) as $request) {
                Coroutine::create(static function () use ($recorder, &$failures): void {
                    try {
                        $recorder->record(Uuid::generate(), Uuid::generate());
                    } catch (RuntimeException $failure) {
                        $failures[] = $failure::class;
                    }
                });
            }
        });

        self::assertSame([ManualOccurrencesBusy::class, RuntimeException::class], $failures);
    }
}
