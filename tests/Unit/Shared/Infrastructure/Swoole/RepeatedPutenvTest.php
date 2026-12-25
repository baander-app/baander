<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\PhpProcess;

/**
 * Swoole's thread build replaces putenv(). Large values make the C library unmap a freed
 * string, so a call that still reads it ends the process with a segmentation fault.
 */
final class RepeatedPutenvTest extends TestCase
{
    public function testAVariableMayBeSetAndUnsetAgainAndAgain(): void
    {
        $process = new PhpProcess(<<<'PHP'
            <?php
            for ($i = 1; $i <= 500; ++$i) {
                putenv('BAANDER_PROBE=' . str_repeat('x', 200_000 + $i * 4096));
                if ($i % 3 === 0) {
                    putenv('BAANDER_PROBE');
                }
            }
            echo strlen(getenv('BAANDER_PROBE')), ' ', getenv('BAANDER_NEIGHBOUR');
            PHP, env: ['BAANDER_NEIGHBOUR' => 'kept']);

        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getExitCodeText() . $process->getErrorOutput());
        self::assertSame('2248000 kept', $process->getOutput());
    }
}
