<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Logging;

use App\Shared\Infrastructure\Logging\PollingQueryLogFilter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Symfony\Component\Yaml\Yaml;

use function Swoole\Coroutine\run;

#[CoversClass(PollingQueryLogFilter::class)]
final class PollingQueryLogFilterTest extends TestCase
{
    private TestHandler $log;
    private Logger $doctrine;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
        $this->doctrine = new Logger('doctrine', [new PollingQueryLogFilter(), $this->log]);
    }

    public function testThePollsStatementsStayOutOfTheLogAndItsFailuresDoNot(): void
    {
        $result = null;
        run(function () use (&$result): void {
            $this->doctrine->debug('before');
            $result = PollingQueryLogFilter::run(function (): int {
                $this->doctrine->debug('poll');
                $this->doctrine->error('failure');
                $this->doctrine->withName('messenger')->debug('other channel');

                return 3;
            });
            $this->doctrine->debug('after');
        });

        self::assertSame(3, $result);
        self::assertSame(['before', 'failure', 'other channel', 'after'], $this->messages());
    }

    public function testARequestBesideThePollKeepsItsStatements(): void
    {
        run(function (): void {
            Coroutine::create(static fn () => PollingQueryLogFilter::run(static fn () => Coroutine::sleep(0.01)));
            $this->doctrine->debug('request');
        });

        self::assertSame(['request'], $this->messages());
    }

    public function testAnExceptionEndsThePoll(): void
    {
        run(function (): void {
            try {
                PollingQueryLogFilter::run(static fn () => throw new \LogicException('stop'));
            } catch (\LogicException) {
            }
            $this->doctrine->debug('after');
        });

        self::assertSame(['after'], $this->messages());
    }

    public function testOutsideACoroutineEverythingIsLogged(): void
    {
        self::assertSame(1, PollingQueryLogFilter::run(function (): int {
            $this->doctrine->debug('poll');

            return 1;
        }));
        self::assertSame(['poll'], $this->messages());
    }

    public function testADevelopmentKernelAsksTheFilterFirst(): void
    {
        $configuration = Yaml::parseFile(dirname(__DIR__, 5) . '/config/packages/monolog.yaml');
        $handlers = $configuration['when@dev']['monolog']['handlers'];

        self::assertSame(PollingQueryLogFilter::class, reset($handlers)['id'] ?? null);
    }

    /** @return list<string> */
    private function messages(): array
    {
        return array_values(array_map(static fn (LogRecord $record): string => $record->message, $this->log->getRecords()));
    }
}
