<?php

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Logs each test a process starts to `<directory>/<pid>.log`. ParaTest reports a file only when
 * its process takes the next one or exits, so nothing else names the test in which a lane
 * stopped. The last line is that test, or `finished` when the process ran all its tests and did
 * not exit.
 */
final class RunningTestRecorder implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $file = $parameters->get('directory') . '/' . getmypid() . '.log';
        $facade->registerSubscribers(
            new readonly class($file) implements PreparationStartedSubscriber {
                public function __construct(private string $file)
                {
                }

                public function notify(PreparationStarted $event): void
                {
                    RunningTestRecorder::append($this->file, $event->test()->id());
                }
            },
            new readonly class($file) implements ExecutionFinishedSubscriber {
                public function __construct(private string $file)
                {
                }

                public function notify(ExecutionFinished $event): void
                {
                    RunningTestRecorder::append($this->file, 'finished');
                }
            },
        );
    }

    public static function append(string $file, string $entry): void
    {
        file_put_contents($file, date('H:i:s ') . $entry . "\n", FILE_APPEND);
    }
}
