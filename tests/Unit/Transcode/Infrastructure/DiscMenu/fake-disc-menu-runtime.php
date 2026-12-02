<?php

declare(strict_types=1);

/*
 * Stands in for baander-disc-menu. The backup path the worker passes names a JSON scenario:
 * a list of steps that send protocol messages, write raw output, write a file to the Blu-ray
 * scratch, wait for commands, exit or hang. Every received command, end of input and the
 * process's start goes to "<scenario>.log".
 */

[, $format, $root, $backup] = $_SERVER['argv'];
$scenario = $root . '/' . $backup;
$record = static function (array $entry) use ($scenario): void {
    file_put_contents($scenario . '.log', json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
};
$command = static function () use ($record): ?string {
    $line = fgets(STDIN);
    if ($line === false) {
        $record(['eof' => true]);

        return null;
    }
    $line = rtrim($line, "\n");
    $record(['command' => $line]);

    return $line;
};

$record(['pid' => getmypid(), 'arguments' => array_slice($_SERVER['argv'], 1), 'environment' => getenv()]);
$steps = json_decode((string) file_get_contents($scenario), true, flags: JSON_THROW_ON_ERROR);
// Consecutive output goes out in one write, so the worker reads it as one batch.
$output = '';
$flush = static function () use (&$output): void {
    fwrite(STDOUT, $output);
    $output = '';
};
foreach ($steps as $step) {
    if (isset($step['send'])) {
        $header = $step['send'];
        $payload = isset($step['payload64']) ? base64_decode($step['payload64'], true) : ($step['payload'] ?? null);
        if (is_string($payload) && !isset($header['bytes'])) {
            $header['bytes'] = strlen($payload);
        }
        $output .= json_encode($header, JSON_THROW_ON_ERROR) . "\n" . ($payload ?? '');
        continue;
    }
    if (isset($step['raw'])) {
        $output .= $step['raw'];
        continue;
    }
    $flush();
    if (isset($step['stderr'])) {
        fwrite(STDERR, $step['stderr']);
    } elseif (isset($step['await'])) {
        for ($index = 0; $index < $step['await']; ++$index) {
            $line = $command();
            if ($line === null || $line === 'stop') {
                exit(0);
            }
        }
    } elseif (isset($step['scratch'])) {
        file_put_contents($_SERVER['argv'][4] . '/' . $step['scratch'], str_repeat('s', $step['bytes']));
    } elseif (isset($step['exit'])) {
        exit($step['exit']);
    } elseif (isset($step['hang'])) {
        sleep(30);
    }
}
$flush();
while (($line = $command()) !== null && $line !== 'stop') {
    continue;
}
exit(0);
