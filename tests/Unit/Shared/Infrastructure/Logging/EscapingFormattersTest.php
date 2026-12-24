<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Logging;

use App\Shared\Infrastructure\Logging\ConsoleJsonFormatter;
use App\Shared\Infrastructure\Logging\ConsoleLineFormatter;
use App\Shared\Infrastructure\Logging\EscapingJsonFormatter;
use App\Shared\Infrastructure\Logging\EscapingLineFormatter;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Monolog\Handler\ConsoleHandler;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Yaml\Yaml;

final class EscapingFormattersTest extends TestCase
{
    private const string RAW_CONTROL = '/[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]/';

    public function testALineWritesTheControlsOfAnInterpolatedPathAsUnicodeEscapes(): void
    {
        $path = "/music/\e]8;;https://baander.app/x\e\\Disc\e]8;;\e\\/\e[31mred\u{9b}1m\tnext\u{85}line\x7f";
        $interpolate = new PsrLogMessageProcessor();
        $record = $interpolate(self::record("Cannot read {path}\r\nskipped", ['path' => $path, 'note' => "a\r\nb"]));

        $line = new EscapingLineFormatter()->format($record);

        self::assertStringContainsString(
            'Cannot read /music/\u001b]8;;https://baander.app/x\u001b\Disc\u001b]8;;\u001b\/\u001b[31mred\u009b1m' . "\t" . 'next\u0085line\u007f skipped',
            $line,
        );
        self::assertStringContainsString('"path":"/music/\u001b]8;;https://baander.app/x\u001b\\\\Disc', $line);
        self::assertStringEndsWith("\n", $line);
        self::assertSame(1, substr_count($line, "\n"));
        self::assertDoesNotMatchRegularExpression(self::RAW_CONTROL, $line);
        self::assertStringNotContainsString("\r", $line);
    }

    public function testALineWithInvalidUtf8KeepsItsOtherBytes(): void
    {
        $line = new EscapingLineFormatter()->format(self::record("/music/Bj\xf6rk/\e[2J\u{85}a.flac", []));

        self::assertStringContainsString("/music/Bj\xf6rk/" . '\u001b[2J\u0085a.flac', $line);
        self::assertDoesNotMatchRegularExpression(self::RAW_CONTROL, $line);
    }

    public function testTheConsoleWritesTheEscapedLineAsTheFormatterBuiltIt(): void
    {
        $text = "<href=https://baander.app/x>Disc</> \e[31mred \u{9b}1m \u{85}<error>e</error> a\\<b";
        $record = self::record('Skipped ' . $text, ['path' => $text]);

        $written = self::writeToDecoratedConsole($record, new ConsoleLineFormatter());

        self::assertSame(new EscapingLineFormatter()->format($record), $written);
        self::assertStringContainsString(
            'Skipped <href=https://baander.app/x>Disc</> \u001b[31mred \u009b1m \u0085<error>e</error> a\<b',
            $written,
        );
        self::assertDoesNotMatchRegularExpression(self::RAW_CONTROL, $written);
    }

    public function testJsonEscapesDelAndC1AndKeepsEveryOtherByteOfTheLine(): void
    {
        $record = self::record(
            "Skipped \u{85}Björk 中文\x7f \e[2J\r\n",
            ['path' => "/music/\u{9b}31m\x7f/Sigur Rós\t<error>x</error>", 'count' => 3],
        );

        $line = new EscapingJsonFormatter()->format($record);

        $expected = new JsonFormatter()->format($record)
            |> (static fn (string $json): string => str_replace(["\x7f", "\u{85}", "\u{9b}"], ['\u007f', '\u0085', '\u009b'], $json));
        self::assertSame($expected, $line);
        self::assertStringContainsString('Björk 中文', $line);
        self::assertStringEndsWith("}\n", $line);
        self::assertDoesNotMatchRegularExpression(self::RAW_CONTROL, $line);
        $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame($record->message, $decoded['message']);
        self::assertSame($record->context, $decoded['context']);
    }

    public function testEveryDevelopmentAndProductionHandlerNamesAnEscapingFormatter(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 5) . '/config/packages/monolog.yaml');
        $formatters = [
            'dev' => [EscapingLineFormatter::class, ConsoleLineFormatter::class],
            'prod' => [EscapingJsonFormatter::class, ConsoleJsonFormatter::class],
        ];

        foreach ($formatters as $environment => [$escaping, $console]) {
            /** @var array<string, array{type: string, formatter?: string}> $handlers */
            $handlers = $config['when@' . $environment]['monolog']['handlers'];
            // The filter of polling queries writes nothing itself.
            unset($handlers['polling_queries']);
            $expected = array_map(static fn (array $handler): string => $handler['type'] === 'console' ? $console : $escaping, $handlers);

            self::assertSame($expected, array_map(static fn (array $handler): ?string => $handler['formatter'] ?? null, $handlers), $environment);
            self::assertContains($console, $expected, $environment);
        }
    }

    /** @param array<string, mixed> $context */
    private static function record(string $message, array $context): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('2026-12-17 12:00:00 UTC'), 'app', Level::Warning, $message, $context);
    }

    private static function writeToDecoratedConsole(LogRecord $record, ConsoleLineFormatter $formatter): string
    {
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('Cannot open a memory stream.');
        $handler = new ConsoleHandler(new StreamOutput($stream, OutputInterface::VERBOSITY_NORMAL, true));
        $handler->setFormatter($formatter);
        $handler->handle($record);
        rewind($stream);

        return stream_get_contents($stream) ?: '';
    }
}
