<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Kernel;

use App\Kernel;
use PHPUnit\Framework\TestCase;

final class LogDirectoryTest extends TestCase
{
    /** Each container's own directory resolves at runtime, so one compile serves web and both worker units. */
    public function testTheCompiledLogDirectoryIgnoresTheDeploymentLogDirectory(): void
    {
        $previous = $_ENV['BAANDER_LOG_DIR'] ?? null;
        try {
            $_ENV['BAANDER_LOG_DIR'] = '/var/log/baander/control/boot-123';
            $kernel = new Kernel('test', false);
            self::assertSame($kernel->getProjectDir() . '/var/log', $kernel->getLogDir());
        } finally {
            if ($previous === null) {
                unset($_ENV['BAANDER_LOG_DIR']);
            } else {
                $_ENV['BAANDER_LOG_DIR'] = $previous;
            }
        }
    }
}
