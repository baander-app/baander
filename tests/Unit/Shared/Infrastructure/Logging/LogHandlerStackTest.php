<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Logging;

use App\Shared\Infrastructure\Logging\ConsoleJsonFormatter;
use App\Shared\Infrastructure\Logging\ConsoleLineFormatter;
use App\Shared\Infrastructure\Logging\EscapingJsonFormatter;
use App\Shared\Infrastructure\Logging\EscapingLineFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Monolog\Handler\ConsoleHandler;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/** The handlers config/packages/monolog.yaml stacks, with php://stderr replaced by a file. */
final class LogHandlerStackTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-log-stack-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('environments')]
    public function testACommandsErrorReachesStderrOnceWithItsPlaceholdersFilledAndBothFiles(string $environment): void
    {
        [$logger, $console] = $this->stack($environment);
        $written = $this->attach($console, OutputInterface::VERBOSITY_NORMAL);

        $logger->error('Cannot read {path}', ['path' => '/music/a.flac']);
        $logger->info('Read {path}', ['path' => '/music/b.flac']);

        self::assertSame(1, substr_count($written(), 'Cannot read /music/a.flac'));
        self::assertStringNotContainsString('Cannot read', $this->file('stderr'));
        self::assertStringContainsString('Read /music/b.flac', $this->file('stderr'));
        self::assertStringNotContainsString('Read /music/b.flac', $written());
        self::assertStringContainsString('Cannot read /music/a.flac', $this->file('error.log'));
        self::assertStringContainsString('Cannot read /music/a.flac', $this->file($environment . '.log'));
    }

    #[DataProvider('environments')]
    public function testAProcessWithoutAConsoleWritesEveryRecordToTheStream(string $environment): void
    {
        [$logger] = $this->stack($environment);

        $logger->warning('Cannot read {path}', ['path' => '/music/a.flac']);

        self::assertSame(1, substr_count($this->file('stderr'), 'Cannot read /music/a.flac'));
    }

    public function testACommandAtDebugVerbosityShowsTheDebugRecordsProductionLeavesOut(): void
    {
        [$logger, $console] = $this->stack('prod');
        $written = $this->attach($console, OutputInterface::VERBOSITY_DEBUG);

        $logger->debug('Looked up {path}', ['path' => '/music/a.flac']);

        self::assertStringContainsString('Looked up /music/a.flac', $written());
        self::assertSame('', $this->file('stderr'));
    }

    /** @return iterable<string, array{string}> */
    public static function environments(): iterable
    {
        yield 'development' => ['dev'];
        yield 'production' => ['prod'];
    }

    /** @return array{LoggerInterface, ConsoleHandler} */
    private function stack(string $environment): array
    {
        $file = Yaml::parseFile(dirname(__DIR__, 5) . '/config/packages/monolog.yaml');
        $config = [...$file['monolog'], ...$file['when@' . $environment]['monolog']];
        // The filter of polling queries writes nothing itself.
        unset($config['handlers']['polling_queries']);
        foreach ($config['handlers'] as $name => $handler) {
            if (isset($handler['path'])) {
                $config['handlers'][$name]['path'] = $this->directory . '/' . ($handler['path'] === 'php://stderr'
                    ? 'stderr'
                    : str_replace('%kernel.environment%', $environment, basename($handler['path'])));
            }
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('kernel.logs_dir', $this->directory);
        $container->setParameter('kernel.debug', false);
        foreach ($file['when@' . $environment]['parameters'] ?? [] as $name => $value) {
            $container->setParameter($name, $value);
        }
        foreach ([EscapingLineFormatter::class, ConsoleLineFormatter::class, EscapingJsonFormatter::class, ConsoleJsonFormatter::class] as $formatter) {
            $container->register($formatter);
        }
        $bundle = new MonologBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), $config);
        $bundle->build($container);
        $container->setAlias('test.logger', 'monolog.logger')->setPublic(true);
        $container->setAlias('test.console', 'monolog.handler.console')->setPublic(true);
        $container->compile(true);

        $logger = $container->get('test.logger');
        $console = $container->get('test.console');
        self::assertInstanceOf(LoggerInterface::class, $logger);
        self::assertInstanceOf(ConsoleHandler::class, $console);

        return [$logger, $console];
    }

    /**
     * @param OutputInterface::VERBOSITY_* $verbosity
     * @return \Closure(): string reads what the console was sent
     */
    private function attach(ConsoleHandler $console, int $verbosity): \Closure
    {
        $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('Cannot open a memory stream.');
        $console->setOutput(new StreamOutput($stream, $verbosity, false));

        return static fn (): string => (string) stream_get_contents($stream, offset: 0);
    }

    private function file(string $name): string
    {
        $path = $this->directory . '/' . $name;

        return is_file($path) ? (string) file_get_contents($path) : '';
    }
}
