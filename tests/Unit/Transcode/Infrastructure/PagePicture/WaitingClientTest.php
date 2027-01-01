<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** A request that waits for a page, on a real process-mode Swoole server (waiting-client-probe.php). */
final class WaitingClientTest extends TestCase
{
    private string $directory;
    private Process $server;
    private string $url;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-waiting-client-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->server = new Process([PHP_BINARY, __DIR__ . '/waiting-client-probe.php', $this->directory]);
        $this->server->setEnv(['XDEBUG_MODE' => 'off']);
        $this->server->setTimeout(60);
        $this->server->start();
        $this->await(fn (): bool => is_file($this->directory . '/port') || !$this->server->isRunning());
        self::assertFileExists($this->directory . '/port', $this->server->getErrorOutput() . $this->server->getOutput());
        $this->url = 'http://127.0.0.1:' . file_get_contents($this->directory . '/port');
    }

    protected function tearDown(): void
    {
        $this->server->stop(2, SIGTERM);
        new Filesystem()->remove($this->directory);
    }

    public function testAClientThatGivesUpWaitsNoMoreAndLeavesAnotherReaderTheirs(): void
    {
        $leaves = $this->ask('/pages/12');
        $stays = $this->ask('/pages/14');
        $this->await(fn (): bool => count($this->waiting()) === 2);

        $leaves->stop(0, SIGKILL);

        $this->await(fn (): bool => count($this->waiting()) === 1);
        self::assertSame([14], $this->waiting());
        usleep(500_000);
        self::assertSame([14], $this->waiting(), 'The client of the other request is still there.');
        file_put_contents($this->directory . '/14', 'picture');
        self::assertSame(0, $stays->wait());
        self::assertSame($this->directory . '/14', $stays->getOutput());
        self::assertSame([], $this->waiting());
    }

    /** A client of its own, as nginx opens a connection for each request that it hands on. */
    private function ask(string $path): Process
    {
        $client = new Process(['curl', '--silent', '--show-error', '--max-time', '30', $this->url . $path]);
        $client->start();

        return $client;
    }

    /** @return list<int> */
    private function waiting(): array
    {
        $client = $this->ask('/waiting');
        $client->wait();

        return json_decode($client->getOutput(), true) ?? [];
    }

    /** @param callable(): bool $isSo */
    private function await(callable $isSo): void
    {
        $deadline = microtime(true) + 10;
        while (!$isSo() && microtime(true) < $deadline) {
            usleep(20_000);
        }
    }
}
