<?php

declare(strict_types=1);

/*
 * A mail server for one message. Prints its port, greets its client after the seconds of the first argument, and
 * writes the message to the file of the second argument, after the lines with its sender and recipients.
 */

[, $delay, $path] = $_SERVER['argv'];
$server = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No port.');
echo parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n";
// The test ends this process, and its client can need long to start.
$client = stream_socket_accept($server, -1) ?: throw new RuntimeException('No client.');
usleep((int) ((float) $delay * 1e6));
fwrite($client, "220 mail.baander.app\r\n");
$isMessage = false;
while (($line = fgets($client)) !== false) {
    $command = strtoupper(substr($line, 0, 4));
    if ($isMessage || $command === 'MAIL' || $command === 'RCPT') {
        file_put_contents($path, $line, FILE_APPEND);
    }
    if ($isMessage && rtrim($line) !== '.') {
        continue;
    }
    fwrite($client, match ($isMessage ? 'END' : $command) {
        'DATA' => "354 go on\r\n",
        'QUIT' => "221 bye\r\n",
        default => "250 ok\r\n",
    });
    $isMessage = !$isMessage && $command === 'DATA';
}
