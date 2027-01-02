<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Mail;

use Symfony\Component\Process\Process;

/** A mail server in a process of its own (mail-server.php) that takes one message and greets its client late. */
final class SlowMailServer
{
    private ?Process $process = null;
    private readonly string $path;

    public function __construct()
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'baander-mail-');
    }

    /** @return string its DSN */
    public function start(float $delay): string
    {
        $this->process = new Process([PHP_BINARY, __DIR__ . '/mail-server.php', (string) $delay, $this->path]);
        $this->process->start();
        $this->process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

        return 'smtp://127.0.0.1:' . trim($this->process->getOutput());
    }

    /** The sender, the recipients and the message. */
    public function received(): string
    {
        return (string) file_get_contents($this->path);
    }

    public function stop(): void
    {
        $this->process?->stop(0);
        unlink($this->path);
    }
}
