<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Logging;

use App\Shared\Infrastructure\Logging\TickFailureLog;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TickFailureLogTest extends TestCase
{
    private TestHandler $records;

    protected function setUp(): void
    {
        $this->records = new TestHandler();
    }

    public function testAnOutageIsOneRecordAndItsRecoveryAnother(): void
    {
        $log = $this->log();
        $first = new RuntimeException('database gone');

        $log->succeeded();
        $log->failed($first);
        $log->failed(new RuntimeException('still gone'));
        $log->failed(new RuntimeException('still gone'));
        $log->succeeded();
        $log->succeeded();

        self::assertSame([['ERROR', 'Tick failed.', 1], ['NOTICE', 'Tick works again.', 3]], $this->logged());
        self::assertSame($first, $this->records->getRecords()[0]->context['exception']);
    }

    public function testAnotherExceptionClassIsLoggedAtOnceButOnlyOncePerOutage(): void
    {
        $log = $this->log();

        foreach ([new RuntimeException(), new RuntimeException(), new LogicException(), new RuntimeException(), new LogicException()] as $error) {
            $log->failed($error);
        }

        self::assertSame([['ERROR', 'Tick failed.', 1], ['ERROR', 'Tick failed.', 2]], $this->logged());
    }

    public function testALongOutageLogsTheFailuresSinceTheLastRecordOncePerInterval(): void
    {
        $log = $this->log(0.05);

        $log->failed(new RuntimeException());
        $log->failed(new RuntimeException());
        usleep(60_000);
        $log->failed(new RuntimeException());

        self::assertSame([['ERROR', 'Tick failed.', 1], ['ERROR', 'Tick failed.', 2]], $this->logged());
    }

    public function testAFailureAfterARecoveryIsLoggedAtOnceAgain(): void
    {
        $log = $this->log();

        $log->failed(new RuntimeException());
        $log->succeeded();
        $log->failed(new RuntimeException());

        self::assertSame([['ERROR', 'Tick failed.', 1], ['NOTICE', 'Tick works again.', 1], ['ERROR', 'Tick failed.', 1]], $this->logged());
    }

    private function log(float $intervalSeconds = 60.0): TickFailureLog
    {
        return new TickFailureLog(new Logger('test', [$this->records]), 'Tick failed.', 'Tick works again.', $intervalSeconds);
    }

    /** @return list<array{string, string, mixed}> */
    private function logged(): array
    {
        return array_map(
            static fn (LogRecord $record): array => [$record->level->getName(), $record->message, $record->context['failures']],
            $this->records->getRecords(),
        );
    }
}
