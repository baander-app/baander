<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DependencyInjection;

use App\Shared\Infrastructure\DependencyInjection\LogDirectoryEnvVarProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LogDirectoryEnvVarProcessorTest extends TestCase
{
    public function testAnAbsoluteDirectoryResolvesWithoutItsTrailingSlash(): void
    {
        self::assertSame('/var/log/baander/control/boot', self::resolve('/var/log/baander/control/boot/'));
        self::assertSame('/', self::resolve('/'));
    }

    public function testAnUnsetDirectoryLeavesTheChoiceToTheDefaultProcessor(): void
    {
        self::assertSame('', self::resolve(''));
        self::assertSame('', self::resolve(null));
    }

    #[DataProvider('refusedDirectories')]
    public function testARelativeOrTraversingDirectoryIsRefused(string $directory): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('BAANDER_LOG_DIR must be an absolute directory without traversal segments.');
        self::resolve($directory);
    }

    /** @return iterable<string,array{string}> */
    public static function refusedDirectories(): iterable
    {
        yield 'relative' => ['var/log'];
        yield 'parent segment' => ['/var/log/../etc'];
        yield 'current segment' => ['/var/./log'];
        yield 'NUL byte' => ["/var/log\0"];
    }

    private static function resolve(?string $value): string
    {
        return new LogDirectoryEnvVarProcessor()->getEnv('baander_log_dir', 'BAANDER_LOG_DIR', static fn (string $name): ?string => $value);
    }
}
