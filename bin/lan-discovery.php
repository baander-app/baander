<?php

declare(strict_types=1);

// Answers searches for servers on the local network: lan-discovery.php <name> <origin>
// Loads neither Composer nor the kernel: the process holds no secret and reads no setting.
require dirname(__DIR__) . '/src/Discovery/Infrastructure/Lan/LanDiscoveryResponder.php';

use App\Discovery\Infrastructure\Lan\LanDiscoveryResponder;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: lan-discovery.php <name> <origin>\n");
    exit(2);
}
$socket = @stream_socket_server('udp://0.0.0.0:' . LanDiscoveryResponder::PORT, $code, $message, STREAM_SERVER_BIND);
if ($socket === false) {
    fwrite(STDERR, 'Cannot listen on UDP port ' . LanDiscoveryResponder::PORT . ': ' . $message . "\n");
    exit(1);
}
$responder = new LanDiscoveryResponder($argv[1], $argv[2]);
fwrite(STDOUT, 'Answering searches on UDP port ' . LanDiscoveryResponder::PORT . ' as "' . $argv[1] . '" at ' . $argv[2] . "\n");
while (true) {
    // A longer datagram arrives cut to this length, which still differs from the request.
    $datagram = stream_socket_recvfrom($socket, 64, 0, $sender);
    if (!is_string($datagram) || !is_string($sender)) {
        continue;
    }
    $answer = $responder->answer($datagram, $sender, hrtime(true) / 1e9);
    if ($answer !== null) {
        // The sender can be unreachable, or gone.
        @stream_socket_sendto($socket, $answer, 0, $sender);
    }
}
