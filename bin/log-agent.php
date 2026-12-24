#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Shared\Infrastructure\LogViewer\Agent\AgentConfiguration;
use App\Shared\Infrastructure\LogViewer\Agent\AgentProtocol;
use App\Shared\Infrastructure\LogViewer\Agent\CheckpointExchange;
use App\Shared\Infrastructure\LogViewer\Agent\CollectionLoop;
use App\Shared\Infrastructure\LogViewer\Agent\Collector;
use App\Shared\Infrastructure\LogViewer\LogIndex;
use Baander\Core\EnvironmentVariable;
use Swoole\Coroutine;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Timer;

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $config = AgentConfiguration::load(getenv(EnvironmentVariable::BAANDER_LOG_AGENT_CONFIG) ?: '/etc/baander/log-agent.json');
    if ('--checkpoint' === ($argv[1] ?? null)) {
        $containerId = $argv[2] ?? '';
        $timeout = 5.0;
        foreach (array_slice($argv, 3) as $argument) {
            if (str_starts_with($argument, '--timeout=')) {
                $timeout = (float) substr($argument, 10);
            }
        }
        $body = json_encode(['containerId' => $containerId, 'timeoutSeconds' => $timeout], JSON_THROW_ON_ERROR);
        $curl = curl_init('http://127.0.0.1:'.$config->get('listenPort', 9509).'/checkpoint');
        // libcurl reads http_proxy from the environment; an empty CURLOPT_PROXY keeps the loopback call and its token off any proxy.
        curl_setopt_array($curl, [CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$config->token(true), 'Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => (int) (min(12, $timeout + 1) * 1000), CURLOPT_PROXY => '']);
        $response = curl_exec($curl);
        $result = is_string($response) ? json_decode($response, true) : [];
        if (true !== ($result['complete'] ?? false)) {
            $answer = is_string($response) ? 'HTTP '.curl_getinfo($curl, CURLINFO_RESPONSE_CODE).': '.($result['error'] ?? 'no error named') : 'No answer: '.curl_error($curl);
            fwrite(STDERR, 'Final log collection incomplete. '.$answer."\n");
            exit(1);
        }
        fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR)."\n");
        exit(0);
    }
    if (!extension_loaded('swoole') || !extension_loaded('sqlite3')) {
        throw new RuntimeException('The log agent requires Swoole and SQLite3.');
    }
    // Verify credentials before binding or starting a collector.
    $config->token();
    $config->token(true);
    $index = new LogIndex($config->get('databasePath'), false, $config->get('maxStorageBytes', 1073741824));
    unset($index);
    $server = new Server($config->get('listenHost', '0.0.0.0'), $config->get('listenPort', 9509));
    // The collector runs as a timer in the same worker as query serving: its stream and file reads
    // are coroutine-scheduled, so a cycle yields to requests, and the read protocol answers from
    // the in-memory tier directly instead of crossing a process boundary.
    $server->set(['worker_num' => 1, 'enable_coroutine' => true, 'http_parse_post' => false, 'package_max_length' => 32768, 'log_file' => '/dev/stderr', 'max_wait_time' => 30, 'hook_flags' => SWOOLE_HOOK_TCP | SWOOLE_HOOK_UDP | SWOOLE_HOOK_UNIX | SWOOLE_HOOK_UDG | SWOOLE_HOOK_SSL | SWOOLE_HOOK_FILE | SWOOLE_HOOK_SLEEP]);
    // Closures capture by value, but workerStart fires only after the fork: the shared box is where
    // the worker publishes the index and protocol it builds and its collection timer, and requests
    // before that moment get a 503.
    $runtime = new stdClass;
    $server->on('workerStart', static function () use ($config, $runtime): void {
        $index = new LogIndex($config->get('databasePath'), false, $config->get('maxStorageBytes', 1073741824), $config->memoryRetentionBytes());
        $runtime->protocol = new AgentProtocol($config, $index);
        $loop = new CollectionLoop(new Collector($config, $index), new CheckpointExchange($config->get('databasePath')), static function (Throwable $error): void {
            $message = str_replace(["\r", "\n"], ' ', $error->getMessage());
            fwrite(STDERR, 'Log collector cycle failed: '.$error::class.': '.mb_strcut($message, 0, 1024, 'UTF-8')."\n");
        }, static fn (): bool => Coroutine::sleep(0.001));
        $runtime->loop = $loop;
        $runtime->collection = Timer::tick(250, static function () use ($loop): void {
            $loop->tick();
        });
    });
    // A stopping worker exits once its event loop drains, and a live tick never lets it drain:
    // Swoole then forces termination after max_wait_time, and a cycle suspended inside a Docker
    // stream generator at that moment fails PHP's shutdown ("Cannot resume an already running
    // generator"), so the agent exits 255. Clearing the tick lets the cycle in flight finish. The
    // containers' records are then written to the disk store, inside that wait and the service's
    // stop grace period.
    $server->on('workerExit', static function () use ($runtime): void {
        if (isset($runtime->collection)) {
            Timer::clear($runtime->collection);
            unset($runtime->collection);
            $runtime->loop->stop(25.0);
        }
    });
    $server->on('request', static function (Request $request, Response $response) use ($config, $runtime): void {
        $response->header('Content-Type', 'application/json');
        $response->header('Cache-Control', 'no-store');
        $path = $request->server['request_uri'] ?? '';
        $authorization = $request->header['authorization'] ?? '';
        if ('/checkpoint' === $path) {
            if ('POST' !== ($request->server['request_method'] ?? '') || !in_array($request->server['remote_addr'] ?? '', ['127.0.0.1', '::1'], true) || !hash_equals('Bearer '.$config->token(true), $authorization)) {
                $response->status(403);
                $response->end('{"error":"Checkpoint access denied."}');
                return;
            }
            try {
                $input = json_decode($request->rawContent(), true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($input) || [] !== array_diff(array_keys($input), ['containerId', 'timeoutSeconds'])) {
                    throw new InvalidArgumentException('Invalid checkpoint fields.');
                }
                $timeout = $input['timeoutSeconds'] ?? 5;
                if (!is_int($timeout) && !is_float($timeout)) {
                    throw new InvalidArgumentException('Invalid checkpoint deadline.');
                }
                $exchange = new CheckpointExchange($config->get('databasePath'));
                $id = $exchange->request($input['containerId'] ?? '', $timeout);
                $result = $exchange->awaitAnswer($id, $timeout, Coroutine::sleep(...), static fn (): float => microtime(true));
                $response->status($result['complete'] ? 200 : 503);
                $response->end(json_encode($result, JSON_THROW_ON_ERROR));
            } catch (Throwable) {
                $response->status(422);
                $response->end('{"error":"Invalid checkpoint request."}');
            }
            return;
        }
        if (!isset($runtime->protocol)) {
            $response->status(503);
            $response->end('{"error":"Agent index unavailable or snapshot expired."}');
            return;
        }
        [$status, $body] = $runtime->protocol->handle($request->server['request_method'] ?? '', $path, $request->get ?? [], $authorization);
        $response->status($status);
        $response->end(json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    });
    $server->start();
} catch (Throwable) {
    fwrite(STDERR, "Log agent failed to start or checkpoint.\n");
    exit(1);
}
