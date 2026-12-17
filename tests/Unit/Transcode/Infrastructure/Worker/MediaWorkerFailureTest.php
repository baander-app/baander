<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Transcode\Infrastructure\Worker\MediaWorkerFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\EnvVarProcessor;

final class MediaWorkerFailureTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function unparseableNumbers(): iterable
    {
        yield 'a word as a float' => ['float', 'abc'];
        yield 'an empty float' => ['float', ''];
        yield 'an overflowing float' => ['float', '1e999'];
        yield 'a word as an int' => ['int', 'abc'];
    }

    #[DataProvider('unparseableNumbers')]
    public function testAnUnparseableNumericVariableIsNamedWithoutItsValue(string $cast, string $value): void
    {
        $error = self::envCastFailure($cast, 'HW_BITRATE_MULTIPLIER', $value);

        self::assertSame([
            'reason' => MediaWorkerFailure::INVALID_ENVIRONMENT_VARIABLE,
            'detail' => sprintf('Non-numeric env var "HW_BITRATE_MULTIPLIER" cannot be cast to %s.', $cast),
        ], MediaWorkerFailure::reason($error));
    }

    public function testAnotherRuntimeExceptionNamesNoReason(): void
    {
        self::assertSame([], MediaWorkerFailure::reason(new \RuntimeException('Non-numeric env var "X" cannot be cast to float. password=secret')));
        self::assertSame([], MediaWorkerFailure::reason(new \RuntimeException('connection refused')));
    }

    private static function envCastFailure(string $cast, string $name, string $value): \Throwable
    {
        try {
            new EnvVarProcessor(new Container())->getEnv($cast, $name, static fn (): string => $value);
        } catch (\Throwable $error) {
            return $error;
        }

        sprintf('The %s cast accepted %s.', $cast, var_export($value, true)) |> self::fail(...);
    }
}
