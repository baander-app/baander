<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\Configurator\WithHttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Swoole opens its log file when it is given its settings and creates no directory. Each boot of
 * the web server logs into a new directory, in which production writes nothing until an error.
 */
final class SwooleLogDirectoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-swoole-log-' . (random_bytes(6) |> bin2hex(...));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** @return iterable<string, array{string}> */
    public static function directories(): iterable
    {
        yield 'a new boot' => ['/web/boot'];
        yield 'an existing one' => [''];
    }

    #[DataProvider('directories')]
    public function testTheLogDirectoryExistsWhenSwooleOpensTheFile(string $boot): void
    {
        new Filesystem()->mkdir($this->directory);
        $file = $this->directory . $boot . '/swoole_prod.log';

        self::assertSame([$file, true], $this->configure($file));
    }

    /** @return array{string, bool} the log file the server is given, and whether its directory exists by then */
    private function configure(string $logFile): array
    {
        $configuration = $this->createStub(HttpServerConfiguration::class);
        $configuration->method('getSwooleSettings')->willReturn(['log_file' => $logFile]);
        $configuration->method('getServerSocket')->willReturn(new Socket());
        $given = ['', false];
        $server = $this->createStub(Server::class);
        $server->method('set')->willReturnCallback(static function (array $settings) use (&$given): bool {
            $given = [$settings['log_file'], is_dir(dirname($settings['log_file']))];

            return true;
        });

        new WithHttpServerConfiguration($configuration, new Swoole())->configure($server);

        return $given;
    }
}
