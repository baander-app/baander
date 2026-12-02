<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Shared\Infrastructure\Worker\OutputTail;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use JsonException;
use LogicException;

/**
 * The disc menu runtime of one session, started directly by the media job: the native
 * execution daemon runs commands without an input channel. The runtime confines itself
 * and dies with its parent. Its output is version 1 of the menu protocol: one JSON header
 * per line, followed by exactly `bytes` payload bytes for cells and overlays. Every bound
 * is checked before a payload is buffered, and anything outside the protocol fails the session.
 */
final class DiscMenuRuntimeProcess
{
    public const string EXECUTABLE = '/usr/bin/baander-disc-menu';
    public const int HEADER_BYTES = 65_536;
    public const int CELL_BYTES = 1_048_576;
    public const int OVERLAY_BYTES = 2_097_152;

    private const int ERROR_TAIL_BYTES = 65_536;
    private const int READ_CHUNK_BYTES = 1_048_576;
    private const int READ_BUDGET_BYTES = 4_194_304;
    private const int PENDING_INPUT_BYTES = 65_536;
    private const int STOP_GRACE_NANOSECONDS = 2_000_000_000;
    private const int COORDINATE_LIMIT = 4096;
    private const int BUTTON_LIMIT = 63;
    private const int PRESENTATION_CELL_LIMIT = 4096;
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
    private const string COMMAND_PATTERN = '/\A(?:key (?:up|down|left|right|enter)|(?:pointer|activate) [0-9]{1,4} [0-9]{1,4}'
        . '|menu (?:root|title|chapter|audio|subtitle)(?: [1-9][0-9]{0,4} [0-9]{1,5}\.[0-9]{3})?|ended [1-9][0-9]{0,4})\z/D';
    /** Largest logical stream number a title message may report: 8 audio and 32 subpicture streams. */
    private const int AUDIO_STREAM_LIMIT = 7;
    private const int SUBTITLE_STREAM_LIMIT = 31;

    private string $output = '';
    private ?DiscMenuRuntimeMessage $header = null;
    private int $payloadBytes = 0;
    private string $input = '';
    private bool $outputEnded = false;
    private bool $stopped = false;
    private ?int $exitCode = null;
    private readonly OutputTail $errors;

    /**
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        private $process,
        private array $pipes,
    ) {
        $this->errors = new OutputTail(self::ERROR_TAIL_BYTES);
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * Starts the runtime on one backup with nothing of the worker's environment.
     *
     * @param list<string> $command the runtime executable, after any interpreter that runs it
     */
    public static function start(array $command, string $backupPath): self
    {
        if (!str_starts_with($backupPath, '/')) {
            throw new DiscMenuFailure('The disc menu could not start.', 'The backup path is not absolute.');
        }
        $process = proc_open(
            [...$command, 'dvd', dirname($backupPath), basename($backupPath)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => '/usr/bin:/bin'],
        );
        if (!is_resource($process)) {
            throw new DiscMenuFailure('The disc menu could not start.', 'proc_open failed.');
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        return new self($process, $pipes);
    }

    /** Whether a member's command is one the runtime's input grammar admits, on one line. */
    public static function accepts(string $command): bool
    {
        return preg_match(self::COMMAND_PATTERN, $command) === 1;
    }

    /**
     * The complete messages available within the wait.
     *
     * @return list<DiscMenuRuntimeMessage>
     */
    public function read(float $waitSeconds): array
    {
        $this->flushInput();
        $streams = array_values(array_filter([$this->pipes[1] ?? null, $this->pipes[2] ?? null], is_resource(...)));
        if ($streams === []) {
            return [];
        }
        if ($waitSeconds > 0) {
            $write = null;
            $except = null;
            $seconds = (int) $waitSeconds;
            // A signal interrupts the wait; the caller polls again.
            @stream_select($streams, $write, $except, $seconds, (int) (($waitSeconds - $seconds) * 1_000_000));
        }
        $this->drainErrors();

        return $this->drainOutput();
    }

    /** Whether the runtime closed its output, which it does only when it exits. */
    public function exited(): bool
    {
        return $this->outputEnded;
    }

    public function send(string $command): void
    {
        if (!self::accepts($command)) {
            throw new LogicException('The disc menu runtime does not accept this command.');
        }
        $this->input .= $command . "\n";
        if (strlen($this->input) > self::PENDING_INPUT_BYTES) {
            throw new DiscMenuFailure('The disc menu stopped accepting input.');
        }
        $this->flushInput();
    }

    /** The newest standard error of the runtime, for diagnostics only. */
    public function errorTail(): string
    {
        $this->drainErrors();

        return $this->errors->contents();
    }

    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    /** Asks the runtime to stop, then kills it after a grace period, and reaps it. */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $stdin = $this->pipes[0] ?? null;
        if (is_resource($stdin)) {
            // Completes a partly written command first; end of input stops the runtime regardless.
            @fwrite($stdin, $this->input . "stop\n");
            fclose($stdin);
        }
        unset($this->pipes[0]);
        $this->input = '';
        $deadline = hrtime(true) + self::STOP_GRACE_NANOSECONDS;
        while ($this->running() && hrtime(true) < $deadline) {
            $this->discardOutput();
            usleep(10_000);
        }
        if ($this->running()) {
            proc_terminate($this->process, SIGKILL);
            // proc_close reports only the raw wait status of a killed process.
            while ($this->running()) {
                usleep(1_000);
            }
        }
        $this->drainErrors();
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $this->pipes = [];
        $code = proc_close($this->process);
        $this->exitCode ??= $code;
    }

    /** @phpstan-impure */
    private function running(): bool
    {
        if ($this->exitCode !== null) {
            return false;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return true;
        }
        // The first status call after exit is the only one that reports the exit code.
        $this->exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];

        return false;
    }

    private function flushInput(): void
    {
        $stdin = $this->pipes[0] ?? null;
        if ($this->input === '' || !is_resource($stdin)) {
            return;
        }
        $written = @fwrite($stdin, $this->input);
        if ($written === false) {
            // The runtime closed its input; its exit shows on the output.
            $this->input = '';

            return;
        }
        $this->input = substr($this->input, $written);
    }

    private function drainErrors(): void
    {
        $stderr = $this->pipes[2] ?? null;
        while (is_resource($stderr) && ($chunk = fread($stderr, 65_536)) !== false && $chunk !== '') {
            $this->errors->append($chunk);
        }
    }

    private function discardOutput(): void
    {
        $this->drainErrors();
        $stdout = $this->pipes[1] ?? null;
        while (is_resource($stdout) && ($chunk = fread($stdout, self::READ_CHUNK_BYTES)) !== false && $chunk !== '') {
            continue;
        }
    }

    /** @return list<DiscMenuRuntimeMessage> */
    private function drainOutput(): array
    {
        $stdout = $this->pipes[1] ?? null;
        $messages = [];
        $budget = self::READ_BUDGET_BYTES;
        while (is_resource($stdout) && $budget > 0) {
            $chunk = fread($stdout, min(self::READ_CHUNK_BYTES, $budget));
            if ($chunk === false || $chunk === '') {
                $this->outputEnded = feof($stdout);
                break;
            }
            $budget -= strlen($chunk);
            $this->output .= $chunk;
            array_push($messages, ...$this->parse());
        }

        return $messages;
    }

    /** @return list<DiscMenuRuntimeMessage> */
    private function parse(): array
    {
        $messages = [];
        while (true) {
            if ($this->header === null) {
                $newline = strpos($this->output, "\n");
                if ($newline === false || $newline > self::HEADER_BYTES) {
                    if (strlen($this->output) > self::HEADER_BYTES) {
                        throw self::invalid('A message header exceeded its size limit.');
                    }
                    break;
                }
                $message = self::decode(substr($this->output, 0, $newline));
                $this->output = substr($this->output, $newline + 1);
                $bytes = $message->fields['bytes'] ?? null;
                if (!is_int($bytes)) {
                    $messages[] = $message;
                    continue;
                }
                $this->header = $message;
                // An overlay carries its action image right after the highlight image.
                $this->payloadBytes = $bytes + self::actionBytes($message->fields);
            }
            if (strlen($this->output) < $this->payloadBytes) {
                break;
            }
            $payload = substr($this->output, 0, $this->payloadBytes);
            $this->output = substr($this->output, $this->payloadBytes);
            $messages[] = $this->header->type === 'overlay'
                ? self::overlay($this->header, $payload)
                : new DiscMenuRuntimeMessage($this->header->type, $this->header->fields, $payload);
            $this->header = null;
        }

        return $messages;
    }

    /** @param array<string, mixed> $fields */
    private static function actionBytes(array $fields): int
    {
        $bytes = $fields['actionBytes'] ?? 0;

        return is_int($bytes) ? $bytes : 0;
    }

    /** Splits an overlay payload into its highlight image and its optional action image, both PNG. */
    private static function overlay(DiscMenuRuntimeMessage $header, string $payload): DiscMenuRuntimeMessage
    {
        $actionBytes = self::actionBytes($header->fields);
        $highlight = substr($payload, 0, strlen($payload) - $actionBytes);
        $action = substr($payload, strlen($highlight));
        if (!str_starts_with($highlight, self::PNG_SIGNATURE) || ($action !== '' && !str_starts_with($action, self::PNG_SIGNATURE))) {
            throw self::invalid('An overlay payload is not a PNG image.');
        }

        return new DiscMenuRuntimeMessage($header->type, $header->fields, $highlight, $action);
    }

    private static function decode(string $line): DiscMenuRuntimeMessage
    {
        try {
            $fields = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw self::invalid('A message header is not valid JSON: ' . $error->getMessage());
        }
        if (!is_array($fields) || array_is_list($fields) || !is_string($fields['type'] ?? null)) {
            throw self::invalid('A message header has no type.');
        }
        /** @var array<string, mixed> $fields */
        $type = $fields['type'];
        $valid = match ($type) {
            'ready' => ($fields['protocol'] ?? null) === 1 && ($fields['format'] ?? null) === 'dvd',
            'cell' => self::integerIn($fields['cell'] ?? null, 1, PHP_INT_MAX)
                && self::integerIn($fields['bytes'] ?? null, 1, self::CELL_BYTES),
            'presentation' => self::validPresentation($fields),
            'overlay' => self::validOverlay($fields),
            'navigate' => in_array($fields['reason'] ?? null, ['activate', 'menu'], true),
            'title' => self::validTitle($fields),
            'ignored' => is_string($fields['command'] ?? null),
            'error' => is_string($fields['message'] ?? null),
            'stopped' => true,
            default => throw self::invalid('The message type ' . substr($type, 0, 64) . ' is unknown.'),
        };
        if (!$valid
            || (array_key_exists('bytes', $fields) && !in_array($type, ['cell', 'overlay'], true))
            || (array_key_exists('actionBytes', $fields) && $type !== 'overlay')
        ) {
            throw self::invalid(sprintf('A %s message has invalid fields.', $type));
        }

        return new DiscMenuRuntimeMessage($type, $fields);
    }

    /** @param array<string, mixed> $fields */
    private static function validPresentation(array $fields): bool
    {
        $cells = $fields['cells'] ?? null;

        return self::integerIn($fields['sequence'] ?? null, 1, PHP_INT_MAX)
            && in_array($fields['mode'] ?? null, DiscMenuPresentation::MODES, true)
            && in_array($fields['domain'] ?? null, ['menu', 'title'], true)
            && in_array($fields['aspect'] ?? null, DiscMenuPresentation::ASPECTS, true)
            && self::integerIn($fields['width'] ?? null, 1, self::COORDINATE_LIMIT)
            && self::integerIn($fields['height'] ?? null, 1, self::COORDINATE_LIMIT)
            && is_array($cells)
            && array_is_list($cells)
            && $cells !== []
            && count($cells) <= self::PRESENTATION_CELL_LIMIT
            && array_all($cells, static fn (mixed $cell): bool => self::integerIn($cell, 1, PHP_INT_MAX))
            && self::validStillSeconds($fields);
    }

    /**
     * A presentation may state its authored still time in seconds; null, or no field, is an
     * infinite still. The session keeps the time of a `still` presentation only.
     *
     * @param array<string, mixed> $fields
     */
    private static function validStillSeconds(array $fields): bool
    {
        $seconds = $fields['stillSeconds'] ?? null;
        if ($seconds === null) {
            return true;
        }

        return self::numberIn($seconds, 0, DiscMenuControl::MAX_SECONDS);
    }

    /** @param array<string, mixed> $fields */
    private static function validOverlay(array $fields): bool
    {
        $buttons = $fields['buttons'] ?? null;

        return self::integerIn($fields['presentation'] ?? null, 0, PHP_INT_MAX)
            && self::integerIn($fields['button'] ?? null, 0, self::BUTTON_LIMIT)
            && self::integerIn($fields['width'] ?? null, 1, self::COORDINATE_LIMIT)
            && self::integerIn($fields['height'] ?? null, 1, self::COORDINATE_LIMIT)
            && self::integerIn($fields['bytes'] ?? null, 1, self::OVERLAY_BYTES)
            && self::integerIn($fields['actionBytes'] ?? 0, 0, self::OVERLAY_BYTES)
            && is_array($buttons)
            && array_is_list($buttons)
            && count($buttons) <= self::BUTTON_LIMIT
            && array_all($buttons, self::validButton(...));
    }

    private static function validButton(mixed $button): bool
    {
        return is_array($button)
            && self::integerIn($button['number'] ?? null, 1, self::BUTTON_LIMIT)
            && array_all(
                ['x1', 'y1', 'x2', 'y2'],
                static fn (string $edge): bool => self::integerIn($button[$edge] ?? null, 0, self::COORDINATE_LIMIT),
            );
    }

    /**
     * The title number, title time and stream numbers are optional; a stream number of -1 means
     * no stream is active.
     *
     * @param array<string, mixed> $fields
     */
    private static function validTitle(array $fields): bool
    {
        $language = static fn (mixed $code): bool => $code === null || (is_string($code) && preg_match('/\A[a-z]{2}\z/D', $code) === 1);
        $optional = static fn (string $field, callable $valid): bool => !array_key_exists($field, $fields) || $valid($fields[$field]);

        return is_string($fields['titleKey'] ?? null)
            && preg_match('/\Advd:title:[1-9][0-9]{0,4}\z/D', $fields['titleKey']) === 1
            && self::integerIn($fields['chapter'] ?? null, 0, 999)
            && $language($fields['audioLanguage'] ?? null)
            && $language($fields['subtitleLanguage'] ?? null)
            && $optional('title', static fn (mixed $title): bool => self::integerIn($title, 1, DiscMenuControl::MAX_TITLE))
            && $optional('seconds', static fn (mixed $seconds): bool => self::numberIn($seconds, 0, DiscMenuControl::MAX_SECONDS))
            && $optional('audio', static fn (mixed $stream): bool => self::integerIn($stream, -1, self::AUDIO_STREAM_LIMIT))
            && $optional('subtitle', static fn (mixed $stream): bool => self::integerIn($stream, -1, self::SUBTITLE_STREAM_LIMIT));
    }

    private static function integerIn(mixed $value, int $minimum, int $maximum): bool
    {
        return is_int($value) && $value >= $minimum && $value <= $maximum;
    }

    private static function numberIn(mixed $value, int $minimum, int $maximum): bool
    {
        return (is_int($value) || (is_float($value) && is_finite($value))) && $value >= $minimum && $value <= $maximum;
    }

    private static function invalid(string $reason): DiscMenuFailure
    {
        return new DiscMenuFailure('The disc menu sent an invalid message.', $reason);
    }
}
