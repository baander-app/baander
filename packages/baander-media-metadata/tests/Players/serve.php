<?php

declare(strict_types=1);

/**
 * The server of `measure.php`: it sends the files of one folder with byte ranges, as Bånder sends an original file, and
 * keeps the recording that a player sends back.
 */

$name = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) |> rawurldecode(...) |> basename(...);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents(getenv('SPOKEN_AUDIO_HEARD') . '/' . $name, file_get_contents('php://input'));
    exit;
}
if ($name === '') {
    exit('<!DOCTYPE html><title>Spoken audio</title><button>Play</button>');
}

$path = getenv('SPOKEN_AUDIO_FILES') . '/' . $name;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}
$size = filesize($path);
[$from, $to] = [0, $size - 1];
if (preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $range) === 1) {
    $from = $range[1] === '' ? $size - (int) $range[2] : (int) $range[1];
    $to = $range[1] === '' || $range[2] === '' ? $size - 1 : min((int) $range[2], $size - 1);
    http_response_code($from > $to ? 416 : 206);
    header(sprintf('Content-Range: bytes %s/%d', $from > $to ? '*' : "$from-$to", $size));
}
header('Accept-Ranges: bytes');
header('Content-Length: ' . max(0, $to - $from + 1));
header('Content-Type: ' . match (pathinfo($name, PATHINFO_EXTENSION)) {
    'mp3' => 'audio/mpeg',
    'm4b', 'mp4' => 'audio/mp4',
    'flac' => 'audio/flac',
    default => 'audio/ogg',
});
$file = fopen($path, 'rb');
fseek($file, $from);
for ($left = $to - $from + 1; $left > 0 && !connection_aborted(); $left -= 65536) {
    echo fread($file, min($left, 65536));
    flush();
}
