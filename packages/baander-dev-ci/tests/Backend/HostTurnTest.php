<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Backend;

use Baander\DevCi\Backend\HostTurn;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;

final class HostTurnTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-host-turn-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testASecondRunWaitsAndNamesTheOneBeforeIt(): void
    {
        $lines = [];
        $first = HostTurn::take($this->directory, '/srv/first', static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        self::assertSame([], $lines);

        $second = HostTurn::take($this->directory, '/srv/second', static function (string $line) use (&$lines, $first): void {
            $lines[] = $line;
            $first->release();
        }, 1);

        self::assertCount(2, $lines);
        self::assertSame('Waiting for another complete backend run on this machine: process ' . getmypid() . ' in /srv/first, started 0 minutes ago', $lines[0]);
        self::assertSame('The other run ended; starting.', $lines[1]);
        $second->release();
    }

    public function testAProgramThatOutlivesTheRunDoesNotHoldTheTurn(): void
    {
        $first = HostTurn::take($this->directory, '/srv/first', self::fail(...));
        $executor = new EngineExecutor(ExecutionContext::bounded(30, getenv()));
        $program = $executor->start(new ProcessSpec(['sleep', '30']));
        try {
            $first->release();
            HostTurn::take($this->directory, '/srv/second', self::fail(...), 1)->release();
            self::assertNull($program->result());
        } finally {
            $executor->close();
        }
    }

    public function testTheTurnGoesWithItsHolder(): void
    {
        $lines = [];
        $say = static function (string $line) use (&$lines): void {
            $lines[] = $line;
        };
        $holder = HostTurn::take($this->directory, '/srv/first', $say);
        unset($holder);
        HostTurn::take($this->directory, '/srv/second', $say)->release();

        self::assertSame([], $lines);
    }
}
