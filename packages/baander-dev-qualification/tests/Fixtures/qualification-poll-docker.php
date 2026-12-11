#!/usr/bin/env php
<?php

declare(strict_types=1);

// A Docker client for the observer protocol and the maintenance poll. It records each command with its
// standard input, streams observer samples that carry the last published request, and answers the
// poll's database, Redis and web probes from files the test writes. Of the application helper's own
// lookups, the library identities come from a file too; the database clock and the metadata sync's
// library jobs have fixed answers.
$root = getenv('QUALIFICATION_POLL_ROOT') ?: throw new RuntimeException('QUALIFICATION_POLL_ROOT is not set.');
$arguments = array_slice($_SERVER['argv'], 1);
if (($arguments[0] ?? null) === '--host') {
    $arguments = array_slice($arguments, 2);
}
$input = in_array('-i', $arguments, true) || in_array('psql', $arguments, true) ? stream_get_contents(STDIN) : '';
file_put_contents($root . '/commands.jsonl', json_encode(['argv' => $arguments, 'stdin' => $input], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
$observer = str_repeat('0', 64);
$redis = str_repeat('7', 64);
$postgres = str_repeat('8', 64);
$command = implode(' ', $arguments);

/** Counts the calls of one probe, so each answers from its own list of replies. */
$next = static function (string $probe) use ($root): int {
    $path = $root . '/' . $probe . '.count';
    $count = is_file($path) ? (int) file_get_contents($path) : 0;
    file_put_contents($path, (string) ($count + 1));
    return $count;
};

switch (true) {
    case $arguments === ['info', '--format', '{{json .}}']:
        echo '{"ID":"fixture-daemon"}';
        break;
    case ($arguments[0] ?? null) === 'create':
        echo $observer, "\n";
        break;
    case $arguments === ['start', '--attach', $observer]:
        $sequence = 0;
        $until = hrtime(true) / 1e9 + 60;
        while (!is_file($root . '/stop') && hrtime(true) / 1e9 < $until) {
            $document = is_file($root . '/current.json') ? json_decode(file_get_contents($root . '/current.json'), true, flags: JSON_THROW_ON_ERROR) : ['phase' => 'startup', 'request' => null];
            echo json_encode(['version' => 1, 'sequence' => $sequence++, 'monotonic' => hrtime(true) / 1e9, 'epochSeconds' => microtime(true),
                'phase' => $document['phase'], 'request' => $document['request']], JSON_THROW_ON_ERROR), "\n";
            usleep(50_000);
        }
        break;
    case $arguments === ['inspect', '--format', '{{.State.Running}}', $observer]:
        echo "true\n";
        break;
    case array_slice($arguments, -3) === ['sh', '-c', 'cat > /state/next.json && mv -f /state/next.json /state/current.json']:
        file_put_contents($root . '/next.json', $input);
        rename($root . '/next.json', $root . '/current.json');
        break;
    case array_slice($arguments, -2) === ['touch', '/state/stop']:
        touch($root . '/stop');
        break;
    case ($arguments[0] ?? null) === 'container' && ($arguments[1] ?? null) === 'inspect':
        fwrite(STDERR, 'Error: No such container: ' . end($arguments) . "\n");
        exit(1);
    case ($arguments[0] ?? null) === 'container' && ($arguments[1] ?? null) === 'ls':
    case ($arguments[0] ?? null) === 'ps':
        break;
    case in_array('psql', $arguments, true) && str_contains($input, "'epochSeconds', extract(epoch FROM statement_timestamp())"):
        echo '[{"epochSeconds":1796980223.5}]', "\n";
        break;
    case in_array('psql', $arguments, true) && str_contains($input, 'FROM libraries WHERE id IN'):
        echo file_get_contents($root . '/libraries.json'), "\n";
        break;
    case in_array('psql', $arguments, true) && str_contains($input, "name = 'SyncLibraryMessage'"):
        echo json_encode(array_map(static fn(int $index): array => ['jobId' => 'library-sync-' . $index, 'status' => 'finished'], [1, 2, 3]), JSON_THROW_ON_ERROR), "\n";
        break;
    case in_array('psql', $arguments, true):
        $replies = json_decode(file_get_contents($root . '/snapshots.json'), true, flags: JSON_THROW_ON_ERROR);
        $reply = $replies[min($next('psql'), count($replies) - 1)];
        if ($reply === null) {
            fwrite(STDERR, "psql: connection to server failed\n");
            exit(2);
        }
        preg_match("/'from', '([^']+)'/", $input, $from);
        echo json_encode(['from' => $from[1] ?? null] + $reply, JSON_THROW_ON_ERROR), "\n";
        break;
    case str_contains($command, 'ps --quiet redis'):
        echo $redis, "\n";
        break;
    case str_contains($command, 'ps --quiet postgres'):
        echo $postgres, "\n";
        break;
    case ($arguments[0] ?? null) === 'inspect' && in_array($arguments[1] ?? null, [$redis, $postgres], true):
        echo json_encode([['Id' => $arguments[1], 'Image' => 'sha256:' . str_repeat($arguments[1][0], 64), 'State' => ['Running' => true],
            'Config' => ['Labels' => ['org.baander.preset.owner' => 'fixture-owner']]]], JSON_THROW_ON_ERROR);
        break;
    case in_array('EVAL', $arguments, true):
        echo is_file($root . '/queues.json') ? file_get_contents($root . '/queues.json') : "NOPERM no permissions\n";
        break;
    case in_array('INFO', $arguments, true):
        echo "# Memory\r\nmaxmemory_policy:noeviction\r\n# Persistence\r\naof_last_write_status:ok\r\n# Stats\r\nevicted_keys:0\r\n";
        break;
    case in_array('app:server:stats', $arguments, true):
        echo '{"missing_workers":[],"worker_errors":[]}', "\n";
        break;
    default:
        fwrite(STDERR, 'Unexpected Docker command: ' . $command . "\n");
        exit(125);
}
