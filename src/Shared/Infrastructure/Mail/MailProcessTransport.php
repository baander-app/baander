<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use App\Shared\Infrastructure\Doctrine\PooledDatabase;
use App\Shared\Infrastructure\Process\ChildCommand;
use App\Shared\Infrastructure\Swoole\Async;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use SwooleBundle\SwooleBundle\Component\Locking\Channel\ChannelMutex;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends mail from a process of its own in a web worker, one at a time; one that waits too long is given up. PHP's
 * network streams do not yield there (HookFlags::webServer()), so a slow mail server would hold up every other
 * request. Elsewhere the mailer's own transport sends directly.
 *
 * The process gets the message and the DSN over its standard input, because both can hold a credential: they
 * never appear in its arguments, in a file or in a queue. It answers with nothing but the class of a failure.
 */
final class MailProcessTransport extends AbstractTransport
{
    private const float MAX_SECONDS = 120.0;
    private const float LONGEST_TURN_SECONDS = 300.0;
    private const float POLL_SECONDS = 0.02;

    private readonly ChannelMutex $turn;

    public function __construct(
        private readonly TransportInterface $direct,
        private readonly PooledDatabase $database,
        #[Autowire('%env(MAILER_DSN)%')]
        #[SensitiveParameter]
        private readonly string $dsn,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
        private readonly float $maxSeconds = self::MAX_SECONDS,
        float $longestTurnSeconds = self::LONGEST_TURN_SECONDS,
    ) {
        parent::__construct($dispatcher, $logger);
        $this->turn = new ChannelMutex(acquireTimeout: $longestTurnSeconds);
    }

    public function __toString(): string
    {
        return (string) $this->direct;
    }

    #[\Override]
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (Async::inCoroutine()) {
            return parent::send($message, $envelope);
        }

        return $message instanceof RehearsedEmail ? null : $this->direct->send($message, $envelope);
    }

    #[\Override]
    protected function doSend(SentMessage $message): void
    {
        $envelope = $message->getEnvelope();
        $mail = json_encode([
            'dsn' => $this->dsn,
            'sender' => $envelope->getSender()->getAddress(),
            'recipients' => array_map(static fn (Address $recipient): string => $recipient->getAddress(), $envelope->getRecipients()),
            'message' => $message->toString() |> base64_encode(...),
            'isRehearsal' => $message->getOriginalMessage() instanceof RehearsedEmail,
        ], JSON_THROW_ON_ERROR);
        if (!$this->database->isInTransaction()) {
            $this->database->release();
        }

        try {
            $this->turn->acquire();
        } catch (RuntimeException $ended) {
            throw new TransportException('The mail was not sent, because earlier ones took too long or the worker ends.', previous: $ended);
        }
        try {
            $this->run($mail);
        } finally {
            $this->turn->release();
        }
    }

    private function run(#[SensitiveParameter] string $mail): void
    {
        $command = ChildCommand::withoutInheritedFiles([PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=0', '-d', 'log_errors=0', dirname(__DIR__, 4) . '/bin/send-mail.php']);
        $pipes = [];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new TransportException('The mail process could not be started.');
        }
        try {
            fwrite($pipes[0], $mail);
            fclose($pipes[0]);
            $deadline = hrtime(true) + (int) ($this->maxSeconds * 1e9);
            while (($status = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadline) {
                    throw new TransportException(sprintf('The mail server did not take the message within %d seconds.', (int) $this->maxSeconds));
                }
                Async::sleep(self::POLL_SECONDS);
            }
            if ($status['exitcode'] !== 0) {
                throw new TransportException('The mail was not sent: ' . stream_get_contents($pipes[1]));
            }
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
            }
            fclose($pipes[1]);
            proc_close($process);
        }
    }
}
