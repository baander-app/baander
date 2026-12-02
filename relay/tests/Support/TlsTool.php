<?php

// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Baander\RegistryTests;

/**
 * The OpenSSL command-line tool built from the pinned release, used as a TLS client and as a
 * TLS peer whose group list the contract chooses. The PHP stream wrapper reports no
 * negotiated group, so the tool is the only witness of the key exchange.
 */
final class TlsTool
{
    public const string HYBRID = 'X25519MLKEM768';

    private function __construct(private readonly string $path) {}

    public static function required(mixed $path): self
    {
        Runtime::requireThat(
            is_string($path) && $path !== '',
            '--openssl is required: the key-exchange group checks run with the pinned OpenSSL tool and are never skipped.',
        );
        return new self($path);
    }

    /**
     * Completes a handshake as a client that offers the given groups and returns the key
     * exchange s_client reports: the group name for a hybrid group, or the peer's temporary
     * key, such as "X25519, 253 bits", for a classical one. Null when the handshake fails.
     *
     * @param list<string> $options
     */
    public function negotiate(int $port, string $name, string $authority, string $groups, array $options = []): ?string
    {
        $result = Runtime::run(
            [
                $this->path,
                's_client',
                '-connect',
                '127.0.0.1:' . $port,
                '-servername',
                $name,
                '-verify_hostname',
                $name,
                '-CAfile',
                $authority,
                '-verify_return_error',
                '-groups',
                $groups,
                ...$options,
            ],
            null,
            10,
        );
        if ($result['code'] !== 0) {
            return null;
        }
        if (preg_match('/^Negotiated TLS1\.3 group: (\S+)$/m', $result['stdout'], $match) === 1) {
            return $match[1];
        }
        Runtime::requireThat(
            preg_match('/^Peer Temp Key: (.+)$/m', $result['stdout'], $match) === 1,
            'The OpenSSL tool reported no key exchange: ' . $result['stdout'] . $result['stderr'],
        );
        return $match[1];
    }

    /**
     * Starts s_server as a TLS peer limited to the given groups. It relays its standard input
     * to the connected client and exits after the given number of connections, which is when
     * its buffered handshake trace reaches the log.
     *
     * @param list<string> $options
     */
    public function peer(int $port, string $certificate, string $key, string $groups, int $connections, string $log, array $options = []): Process
    {
        return new Process(
            [
                $this->path,
                's_server',
                '-accept',
                '127.0.0.1:' . $port,
                '-cert',
                $certificate,
                '-key',
                $key,
                '-groups',
                $groups,
                '-naccept',
                (string) $connections,
                '-quiet',
                '-trace',
                ...$options,
            ],
            $log,
        );
    }

    /**
     * The group of the last ServerHello key share in a finished peer's trace, or the named
     * curve of its TLS 1.2 key exchange. Null when the last handshake sent neither.
     */
    public static function peerGroup(string $log): ?string
    {
        $trace = (string) file_get_contents($log);
        $hello = strrpos($trace, 'ServerHello, Length=');
        if ($hello === false) {
            return null;
        }
        return preg_match('/^\s+(?:NamedGroup|named_curve): (\S+) \(\d+\)$/m', substr($trace, $hello), $match) === 1
            ? $match[1]
            : null;
    }
}
