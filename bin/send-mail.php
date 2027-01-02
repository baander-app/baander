<?php

declare(strict_types=1);

/*
 * Sends one message for MailProcessTransport, which writes it to the standard input, or only prepares it when it is
 * a rehearsal. Loads neither the kernel nor an environment file.
 */

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $mail = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $transport = Transport::fromDsn($mail['dsn']);
    $message = new RawMessage((string) base64_decode($mail['message'], true));
    $envelope = new Envelope(new Address($mail['sender']), array_map(static fn (string $recipient): Address => new Address($recipient), $mail['recipients']));
    if ($mail['isRehearsal'] === false) {
        $transport->send($message, $envelope);
    }
} catch (Throwable $failure) {
    // The text of a failure can quote the recipient, and that of a wrong DSN its password.
    echo $failure::class;
    exit(1);
}
