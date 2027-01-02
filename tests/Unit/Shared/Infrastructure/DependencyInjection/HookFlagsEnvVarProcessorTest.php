<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\DependencyInjection;

use App\Shared\Infrastructure\DependencyInjection\HookFlagsEnvVarProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('swoole')]
final class HookFlagsEnvVarProcessorTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function choices(): iterable
    {
        yield 'true' => ['true', true];
        yield 'one' => ['1', true];
        yield 'false' => ['false', false];
        yield 'zero' => ['0', false];
        yield 'nothing' => ['', false];
    }

    #[DataProvider('choices')]
    public function testQueriesYieldOnlyWhereTheOperatorChoseIt(string $value, bool $yield): void
    {
        $flags = new HookFlagsEnvVarProcessor()->getEnv('baander_web_hooks', 'WEB_QUERIES_YIELD', static fn (string $name): string => $value);

        self::assertSame($yield ? SWOOLE_HOOK_PDO_PGSQL : 0, $flags & SWOOLE_HOOK_PDO_PGSQL);
        self::assertSame(SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_PROC | SWOOLE_HOOK_SLEEP, $flags & ~SWOOLE_HOOK_PDO_PGSQL);
    }

    public function testAMisspeltChoiceStopsTheStart(): void
    {
        $this->expectExceptionMessage('WEB_QUERIES_YIELD must be true or false.');

        new HookFlagsEnvVarProcessor()->getEnv('baander_web_hooks', 'WEB_QUERIES_YIELD', static fn (string $name): string => 'ture');
    }
}
