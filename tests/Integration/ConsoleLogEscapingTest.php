<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Kernel;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Monolog\Handler\ConsoleHandler;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

final class ConsoleLogEscapingTest extends TestCase
{
    private const string PROBE = "/music/<href=https://baander.app/x>Disc</>/\u{9b}31mred \u{85}<error>e</error> back\\";

    private static string $directory;
    private static ConsoleLogEscapingKernel $kernel;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/baander-console-log-' . (random_bytes(8) |> bin2hex(...));
        self::$kernel = new ConsoleLogEscapingKernel(self::$directory);
        self::$kernel->boot();
    }

    public static function tearDownAfterClass(): void
    {
        self::$kernel->shutdown();
        new Filesystem()->remove(self::$directory);
    }

    /** @return iterable<string, array{bool}> */
    public static function decoration(): iterable
    {
        yield 'decorated' => [true];
        yield 'undecorated' => [false];
    }

    #[DataProvider('decoration')]
    public function testAProductionConsoleLineShowsStoredMarkupAsTextAndDecodesToTheRecord(bool $decorated): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Warning, 'Cannot read {path}', ['path' => self::PROBE]);

        $line = $this->writeToConsole($record, $decorated);

        self::assertStringNotContainsString("\e]8;;", $line);
        self::assertDoesNotMatchRegularExpression('/\e\[[0-9;]*m/', $line);
        self::assertStringNotContainsString("\xc2\x85", $line);
        self::assertStringNotContainsString("\xc2\x9b", $line);
        self::assertStringContainsString('<href=https://baander.app/x>Disc</>', $line);
        self::assertStringContainsString('<error>e</error>', $line);
        $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('Cannot read '.self::PROBE, $decoded['message']);
        self::assertSame($record->context, $decoded['context']);
    }

    private function writeToConsole(LogRecord $record, bool $decorated): string
    {
        $handler = self::$kernel->getContainer()->get('monolog.handler.console');
        self::assertInstanceOf(ConsoleHandler::class, $handler);
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('Cannot open a memory stream.');
        $handler->setOutput(new StreamOutput($stream, OutputInterface::VERBOSITY_NORMAL, $decorated));
        try {
            self::assertTrue($handler->isHandling($record));
            $handler->handle($record);
        } finally {
            $handler->close();
        }
        rewind($stream);

        return stream_get_contents($stream) ?: '';
    }
}

final class ConsoleLogEscapingKernel extends Kernel
{
    public function __construct(private readonly string $directory)
    {
        parent::__construct('prod', false);
    }

    public function getProjectDir(): string { return dirname(__DIR__, 2); }
    public function getCacheDir(): string { return $this->directory . '/cache'; }
    public function getLogDir(): string { return $this->directory . '/log'; }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->findDefinition('monolog.handler.console')->setPublic(true);
            }
        });
    }
}
