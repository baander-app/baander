<?php

declare(strict_types=1);

namespace App\Tests\Integration;

/**
 * A forked fake dockerd whose /logs and /events responses are followed streams: the connection
 * stays open and the child pushes whatever the backing files gain. A /logs request with a
 * malformed since is refused; without follow=1 it answers the current file as a bounded body,
 * and when the stop file exists the container is stopped, so a new follower and an open one
 * both get the tail and an end of stream. Every other path answers from a resolver and closes.
 */
final class LogAgentStreamingDaemon
{
    /**
     * @param resource $listener a unix socket server the child takes over
     * @param array<string, callable(array<string,string>):string> $bodies non-streaming bodies by path
     * @return int the child pid
     */
    public static function spawn($listener, array $bodies, string $logsFile, string $eventsFile, string $requestsFile, string $stopFile): int
    {
        $pid = pcntl_fork();
        if (0 !== $pid) {
            return $pid;
        }
        $connections = [];
        while (true) {
            $read = [$listener];
            foreach ($connections as $state) {
                if ('headers' === $state['phase']) {
                    $read[] = $state['connection'];
                }
            }
            $write = $except = null;
            if (false === stream_select($read, $write, $except, 0, 100000)) {
                exit(1);
            }
            foreach ($read as $ready) {
                if ($ready === $listener) {
                    $connection = @stream_socket_accept($listener, 0);
                    if (is_resource($connection)) {
                        stream_set_blocking($connection, false);
                        $connections[(int) $connection] = ['connection' => $connection, 'phase' => 'headers', 'buffer' => ''];
                    }
                    continue;
                }
                $state = $connections[(int) $ready];
                $state['buffer'] .= (string) fread($ready, 65536);
                if (!str_contains($state['buffer'], "\r\n\r\n")) {
                    continue;
                }
                [$request] = explode("\r\n\r\n", $state['buffer'], 2);
                $uri = explode(' ', trim((string) strtok($request, "\r\n")))[1] ?? '';
                $path = (string) parse_url($uri, PHP_URL_PATH);
                parse_str((string) parse_url($uri, PHP_URL_QUERY), $parameters);
                file_put_contents($requestsFile, $path."\n", FILE_APPEND);
                if ('/v1.45/events' === $path) {
                    $connections[(int) $ready] = self::stream($ready, $eventsFile, $state);
                } elseif (str_ends_with($path, '/logs')) {
                    if (isset($parameters['since']) && !preg_match('/^\d+(?:\.\d{1,9})?$/D', (string) $parameters['since'])) {
                        fwrite($ready, "HTTP/1.0 400 Bad Request\r\nContent-Length: 0\r\n\r\n");
                        fclose($ready);
                        unset($connections[(int) $ready]);
                        continue;
                    }
                    if (!isset($parameters['follow']) || is_file($stopFile)) {
                        $body = (string) file_get_contents($logsFile);
                        // A bounded answer can dwarf the socket buffer: write it blocking, as the
                        // collector drains it from its own process, then close.
                        stream_set_blocking($ready, true);
                        fwrite($ready, "HTTP/1.0 200 OK\r\nContent-Length: ".strlen($body)."\r\n\r\n");
                        $offset = 0;
                        while ($offset < strlen($body)) {
                            $written = fwrite($ready, substr($body, $offset, 65536));
                            if (false === $written || 0 === $written) {
                                break;
                            }
                            $offset += $written;
                        }
                        fclose($ready);
                        unset($connections[(int) $ready]);
                        continue;
                    }
                    $connections[(int) $ready] = self::stream($ready, $logsFile, $state);
                } else {
                    $body = isset($bodies[$path]) ? $bodies[$path]($parameters) : 'unexpected';
                    // A bounded answer can dwarf the socket buffer: write it blocking, as the
                    // collector drains it from its own process, then close.
                    stream_set_blocking($ready, true);
                    fwrite($ready, "HTTP/1.0 200 OK\r\nContent-Length: ".strlen($body)."\r\n\r\n");
                    $offset = 0;
                    while ($offset < strlen($body)) {
                        $written = fwrite($ready, substr($body, $offset, 65536));
                        if (false === $written || 0 === $written) {
                            break;
                        }
                        $offset += $written;
                    }
                    fclose($ready);
                    unset($connections[(int) $ready]);
                }
            }
            foreach ($connections as $key => $state) {
                if ('stream' !== $state['phase']) {
                    continue;
                }
                clearstatcache(true, $state['file']);
                $size = (int) filesize($state['file']);
                if ($size > $state['sent']) {
                    $bytes = (string) file_get_contents($state['file'], false, null, $state['sent'], $size - $state['sent']);
                    $written = fwrite($state['connection'], $bytes);
                    if (is_int($written) && $written > 0) {
                        // Only the bytes the socket accepted count as sent; a short write resumes here.
                        $connections[$key]['sent'] += $written;
                    }
                }
                // Stopping a container ends its followed log streams once the tail is out, as dockerd does.
                if ($state['file'] === $logsFile && is_file($stopFile) && $connections[$key]['sent'] >= $size) {
                    fclose($state['connection']);
                    unset($connections[$key]);
                }
            }
        }
    }

    /**
     * @param resource $connection
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private static function stream($connection, string $file, array $state): array
    {
        $body = (string) file_get_contents($file);
        fwrite($connection, "HTTP/1.0 200 OK\r\nConnection: close\r\n\r\n".$body);
        $state['phase'] = 'stream';
        $state['file'] = $file;
        $state['sent'] = strlen($body);

        return $state;
    }
}
