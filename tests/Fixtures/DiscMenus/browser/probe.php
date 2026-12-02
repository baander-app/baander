<?php

declare(strict_types=1);

/*
 * Disposable loopback bridge for checking frames and keys from a native menu.
 * It runs inside the proof image as a single file, so it loads no Composer
 * packages. Each connection is served by a forked child: a frame capture never
 * delays a key, and file locks serialize captures and player commands.
 */

const PROBE_USAGE = "Usage: php probe.php dvd|bluray SOURCE --log DIRECTORY [--vout xcb_x11|gl]\n";
const PROBE_KEYS = [
    'ArrowUp' => 'key key-nav-up',
    'ArrowDown' => 'key key-nav-down',
    'ArrowLeft' => 'key key-nav-left',
    'ArrowRight' => 'key key-nav-right',
    'Enter' => 'key key-nav-activate',
];
const PROBE_VIEW = <<<'HTML'
<!doctype html>
<meta charset="utf-8">
<title>Disc menu runtime proof</title>
<h1>Disc menu runtime proof</h1>
<img id="frame" width="640" style="max-width:100%;height:auto" alt="Captured native player frame">
<div id="controls"></div>
<p id="status" role="status"></p>
<script>
const frame = document.querySelector('#frame');
const buttons = document.querySelector('#controls');
const status = document.querySelector('#status');
const keys = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter'];
let revision = 0;

async function press(key) {
  try {
    const reply = await fetch('key', {method: 'POST', body: key});
    if (!reply.ok) throw new Error('Menu input failed');
    status.textContent = '';
  } catch {
    status.textContent = 'Menu input failed';
  }
}

async function nextFrame() {
  frame.src = 'frame?index=' + revision++;
}

frame.addEventListener('load', () => setTimeout(nextFrame, 100));
frame.addEventListener('error', () => setTimeout(nextFrame, 250));
for (const key of keys) {
  const button = document.createElement('button');
  button.textContent = key;
  button.addEventListener('click', () => press(key));
  buttons.append(button);
}
document.addEventListener('keydown', (event) => {
  if (keys.includes(event.key)) {
    event.preventDefault();
    press(event.key);
  }
});
nextFrame();
</script>

HTML;

/**
 * @param list<string> $arguments
 * @return array{kind: string, source: string, log: string, vout: string}
 */
function probeArguments(array $arguments): array
{
    $values = ['log' => null, 'vout' => 'gl'];
    $positionals = [];
    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if (str_starts_with($argument, '--')) {
            [$name, $value] = str_contains($argument, '=') ? explode('=', substr($argument, 2), 2) : [substr($argument, 2), $arguments[++$index] ?? null];
            if (!array_key_exists($name, $values) || $value === null) {
                throw new InvalidArgumentException('Unknown option or missing value: ' . $argument);
            }
            $values[$name] = $value;
            continue;
        }
        $positionals[] = $argument;
    }
    if (count($positionals) !== 2 || !in_array($positionals[0], ['dvd', 'bluray'], true)
        || $values['log'] === null || !in_array($values['vout'], ['xcb_x11', 'gl'], true)) {
        throw new InvalidArgumentException('Invalid arguments.');
    }
    $source = realpath($positionals[1]) ?: throw new InvalidArgumentException('No such source: ' . $positionals[1]);
    return ['kind' => $positionals[0], 'source' => $source, 'log' => $values['log'], 'vout' => $values['vout']];
}

/**
 * @param resource $process
 * @phpstan-impure
 */
function probeRunning($process): bool
{
    return proc_get_status($process)['running'];
}

/** @param resource $process */
function probeStop($process): void
{
    foreach ([SIGTERM, SIGKILL] as $signal) {
        if (!probeRunning($process)) {
            break;
        }
        proc_terminate($process, $signal);
        for ($wait = 0; $wait < 30 && probeRunning($process); $wait++) {
            usleep(100_000);
        }
    }
    proc_close($process);
}

/**
 * @param resource $log
 * @return array{resource, string}
 */
function probeStartDisplay($log, string $geometry): array
{
    $process = proc_open(
        ['Xvfb', '-displayfd', '3', '-screen', '0', $geometry . 'x24', '-nolisten', 'tcp', '-ac', '-extension', 'DRI3'],
        [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log, 3 => ['pipe', 'w']],
        $pipes,
    );
    if ($process === false) {
        throw new RuntimeException('Cannot start Xvfb');
    }
    $ready = [$pipes[3]];
    $none = [];
    $number = @stream_select($ready, $none, $none, 5) === 1 ? trim((string) fgets($pipes[3])) : null;
    fclose($pipes[3]);
    if ($number === null) {
        probeStop($process);
        throw new RuntimeException('Xvfb did not start within five seconds');
    }
    if (!ctype_digit($number)) {
        probeStop($process);
        throw new RuntimeException('Xvfb did not return a display number');
    }
    return [$process, ':' . $number];
}

/**
 * Without a socket client the remote-control interface reads standard input. That input
 * is a pipe whose write end stays open and silent for the player's lifetime, and
 * --rc-fake-tty accepts the pipe as a terminal. With a proc_open pseudo-terminal in its
 * place, the HDMV menu highlight was still absent 1.5 seconds after a navigation key;
 * with the pipe it had moved.
 *
 * @param array{kind: string, source: string, log: string, vout: string} $arguments
 * @param resource $log
 * @return array{resource, resource}
 */
function probeStartPlayer(array $arguments, string $display, string $directory, $log): array
{
    $command = [
        '/usr/bin/cvlc', '--ignore-config', '--no-one-instance', '--no-dbus', '-vv',
        '--intf', 'oldrc', '--rc-fake-tty', '--rc-unix', $directory . '/control.sock',
        '--quiet-synchro', '--no-video-title-show', '--no-osd', '--fullscreen',
        '--video-x', '0', '--video-y', '0', '--aout', 'dummy',
        '--vout', $arguments['vout'], '--avcodec-hw', 'none', '--dvdnav-menu', '--bluray-menu',
        $arguments['kind'] . '://' . $arguments['source'],
    ];
    $environment = array_replace(getenv(), ['HOME' => $directory, 'DISPLAY' => $display, 'LANG' => 'C.UTF-8', 'LIBGL_ALWAYS_SOFTWARE' => '1']);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes, null, $environment);
    if ($process === false) {
        throw new RuntimeException('Cannot start the player');
    }
    return [$process, $pipes[0]];
}

/**
 * Copies the root window with one XGetImage request and hands the BGRX rows to GD as an
 * uncompressed top-down TGA. For a 1920x1080 screen in the proof image the request took
 * about 7 ms and the decode, scale and JPEG about 21 ms; ImageMagick's X reader with its
 * thumbnail and JPEG took about 130 ms, and GD's BMP reader alone 53 ms.
 */
function probeScreen(string $directory): string
{
    $x11 = FFI::cdef(<<<'C'
        typedef struct _XDisplay Display;
        Display *XOpenDisplay(const char *name);
        int XCloseDisplay(Display *display);
        unsigned long XDefaultRootWindow(Display *display);
        int XDefaultScreen(Display *display);
        int XDisplayWidth(Display *display, int screen);
        int XDisplayHeight(Display *display, int screen);
        void *XGetImage(Display *display, unsigned long drawable, int x, int y, unsigned int width, unsigned int height, unsigned long plane_mask, int format);
        int XFree(void *data);
        C, 'libX11.so.6');
    $display = $x11->XOpenDisplay(null) ?? throw new RuntimeException('Cannot open the display');
    try {
        $screen = $x11->XDefaultScreen($display);
        $width = $x11->XDisplayWidth($display, $screen);
        $height = $x11->XDisplayHeight($display, $screen);
        // All planes (-1 as unsigned long) in ZPixmap format (2).
        $image = $x11->XGetImage($display, $x11->XDefaultRootWindow($display), 0, 0, $width, $height, -1, 2)
            ?? throw new RuntimeException('Cannot read the screen');
        // The LP64 XImage: char *data at byte 16; byte_order, bytes_per_line and bits_per_pixel are ints 6, 11 and 12.
        $fields = $x11->cast('int *', $image);
        $data = $x11->cast('char **', $image)[2];
        try {
            if ($fields[12] !== 32 || $fields[6] !== 0 || $fields[11] !== $width * 4) {
                throw new RuntimeException('The screen is not 32-bit little-endian');
            }
            $pixels = FFI::string($data, $width * 4 * $height);
        } finally {
            $x11->XFree($data);
            $x11->XFree($image);
        }
    } finally {
        $x11->XCloseDisplay($display);
    }
    // Image type 2 (uncompressed true colour), 32 bits per pixel, descriptor: 8 attribute bits, top-left origin.
    $file = $directory . '/frame.tga';
    $targa = pack('CCCvvCvvvvCC', 0, 0, 2, 0, 0, 0, 0, 0, $width, $height, 32, 0x28) . $pixels;
    if (file_put_contents($file, $targa) !== strlen($targa)) {
        throw new RuntimeException('Cannot stage the screen');
    }
    $frame = imagecreatefromtga($file) ?: throw new RuntimeException('Cannot decode the screen');
    $scale = min(640 / $width, 480 / $height, 1);
    $thumbnail = imagescale($frame, (int) round($width * $scale), (int) round($height * $scale))
        ?: throw new RuntimeException('Cannot scale the screen');
    ob_start();
    imagejpeg($thumbnail, null, 88);
    return (string) ob_get_clean();
}

function probeFrame(string $directory): string
{
    $lock = fopen($directory . '/frame.lock', 'c') ?: throw new RuntimeException('Cannot open the frame lock');
    flock($lock, LOCK_EX);
    try {
        return probeScreen($directory);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function probeCommand(string $directory, string $command): string
{
    $lock = fopen($directory . '/command.lock', 'c') ?: throw new RuntimeException('Cannot open the command lock');
    flock($lock, LOCK_EX);
    try {
        $link = @stream_socket_client('unix://' . $directory . '/control.sock', $code, $message, 0.2);
        if ($link === false) {
            throw new RuntimeException('Cannot reach the player: ' . $message);
        }
        stream_set_timeout($link, 0, 200_000);
        fwrite($link, $command . "\n");
        $response = '';
        while (strlen($response) < 65536) {
            $data = fread($link, 4096);
            if ($data === false || $data === '' && (feof($link) || stream_get_meta_data($link)['timed_out'])) {
                break;
            }
            $response .= $data;
        }
        fclose($link);
        return mb_scrub($response, 'UTF-8');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** @param resource $connection */
function probeReply($connection, int $status, string $type, string $body): void
{
    $reasons = [200 => 'OK', 400 => 'Bad Request', 404 => 'Not Found', 503 => 'Service Unavailable'];
    fwrite($connection, sprintf(
        "HTTP/1.0 %d %s\r\nContent-Type: %s\r\nContent-Length: %d\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n",
        $status,
        $reasons[$status],
        $type,
        strlen($body),
    ) . $body);
}

/** @param resource $connection */
function probeServe($connection, string $root, string $directory): void
{
    stream_set_timeout($connection, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && strlen($head) < 16384) {
        $line = fgets($connection);
        if ($line === false) {
            return;
        }
        $head .= $line;
    }
    $lines = explode("\r\n", $head);
    [$method, $target] = explode(' ', $lines[0]) + [1 => ''];
    $path = explode('?', $target, 2)[0];
    $length = null;
    foreach (array_slice($lines, 1) as $header) {
        if (stripos($header, 'content-length:') === 0) {
            $length = substr($header, strlen('content-length:')) |> trim(...);
        }
    }
    if ($method === 'GET' && $path === $root) {
        probeReply($connection, 200, 'text/html; charset=utf-8', PROBE_VIEW);
        return;
    }
    if ($method === 'GET' && $path === $root . 'frame') {
        try {
            $frame = probeFrame($directory);
        } catch (Throwable) {
            probeReply($connection, 503, 'text/plain; charset=utf-8', '');
            return;
        }
        probeReply($connection, 200, 'image/jpeg', $frame);
        return;
    }
    if ($method === 'GET' && $path === $root . 'state') {
        $state = [];
        foreach (['title', 'chapter', 'get_time'] as $name) {
            $state[$name] = probeCommand($directory, $name);
        }
        probeReply($connection, 200, 'application/json', json_encode($state, JSON_THROW_ON_ERROR));
        return;
    }
    if ($method !== 'POST' || $path !== $root . 'key') {
        probeReply($connection, 404, 'text/plain; charset=utf-8', '');
        return;
    }
    if ($length === null || !ctype_digit($length) || (int) $length < 1 || (int) $length > 16) {
        probeReply($connection, 400, 'text/plain; charset=utf-8', '');
        return;
    }
    $key = (string) stream_get_contents($connection, (int) $length);
    $command = PROBE_KEYS[$key] ?? null;
    if ($command === null) {
        probeReply($connection, 400, 'text/plain; charset=utf-8', '');
        return;
    }
    try {
        $response = probeCommand($directory, $command);
    } catch (Throwable) {
        probeReply($connection, 503, 'text/plain; charset=utf-8', '');
        return;
    }
    probeReply($connection, 200, 'text/plain; charset=utf-8', $response);
}

function probeRemove(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                probeRemove($path . '/' . $entry);
            }
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
}

try {
    $arguments = probeArguments(array_slice($_SERVER['argv'], 1));
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . PROBE_USAGE);
    exit(2);
}
$signals = new class {
    public bool $stopping = false;
};
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static function () use ($signals): void {
    $signals->stopping = true;
});
pcntl_signal(SIGINT, static function () use ($signals): void {
    $signals->stopping = true;
});
if (!is_dir($arguments['log']) && !mkdir($arguments['log'], 0777, true)) {
    fwrite(STDERR, "Cannot create the log directory\n");
    exit(1);
}
$directory = sys_get_temp_dir() . '/baander-disc-' . bin2hex(random_bytes(6));
$cleanup = [];
$status = 0;
try {
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create the work directory');
    }
    $cleanup[] = static fn() => probeRemove($directory);
    $displayLog = fopen($arguments['log'] . '/xvfb.log', 'wb') ?: throw new RuntimeException('Cannot open xvfb.log');
    $cleanup[] = static fn() => fclose($displayLog);
    $playerLog = fopen($arguments['log'] . '/vlc.log', 'wb') ?: throw new RuntimeException('Cannot open vlc.log');
    $cleanup[] = static fn() => fclose($playerLog);
    [$displayProcess, $display] = probeStartDisplay($displayLog, $arguments['kind'] === 'bluray' ? '1920x1080' : '640x480');
    $cleanup[] = static fn() => probeStop($displayProcess);
    [$player, $playerInput] = probeStartPlayer($arguments, $display, $directory, $playerLog);
    $cleanup[] = static fn() => fclose($playerInput);
    $cleanup[] = static fn() => probeStop($player);
    $control = $directory . '/control.sock';
    for ($attempt = 0; $attempt < 50 && @filetype($control) !== 'socket'; $attempt++) {
        if (!probeRunning($player)) {
            throw new RuntimeException('Player exited before producing a control socket');
        }
        usleep(100_000);
    }
    if (@filetype($control) !== 'socket') {
        throw new RuntimeException('Player did not produce a control socket');
    }
    // The screen grabber reads the display from the environment; forked children inherit it.
    putenv('DISPLAY=' . $display);
    $encoded = base64_encode(random_bytes(15));
    $token = rtrim(strtr($encoded, '+/', '-_'), '=');
    $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message) ?: throw new RuntimeException('Cannot listen: ' . $message);
    $cleanup[] = static fn() => fclose($server);
    $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':') ?: ':0', 1);
    echo 'http://127.0.0.1:', $port, '/', $token, "/\n";
    $children = [];
    while (!$signals->stopping) {
        foreach ($children as $index => $child) {
            if (pcntl_waitpid($child, $childStatus, WNOHANG) !== 0) {
                unset($children[$index]);
            }
        }
        $ready = [$server];
        $none = [];
        if (@stream_select($ready, $none, $none, 0, 250_000) !== 1) {
            continue;
        }
        $connection = @stream_socket_accept($server, 0);
        if ($connection === false) {
            continue;
        }
        $child = pcntl_fork();
        if ($child === 0) {
            pcntl_signal(SIGTERM, SIG_DFL);
            fclose($server);
            try {
                probeServe($connection, '/' . $token . '/', $directory);
            } catch (Throwable) {
            }
            fclose($connection);
            // exit skips the enclosing finally block: the display, player and work directory stay the parent's.
            exit(0);
        }
        fclose($connection);
        if ($child > 0) {
            $children[] = $child;
        }
    }
    foreach ($children as $child) {
        pcntl_waitpid($child, $childStatus);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    foreach (array_reverse($cleanup) as $step) {
        try {
            $step();
        } catch (Throwable) {
        }
    }
}
exit($status);
