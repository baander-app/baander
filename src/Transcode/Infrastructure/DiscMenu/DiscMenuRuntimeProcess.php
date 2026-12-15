<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Shared\Domain\ValueObject\DiscFormat;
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
 * is checked before a payload is buffered, and anything outside the protocol fails the session,
 * as does a message the runtime leaves incomplete for longer than its progress deadline. Each
 * read of its output, its error output or output being discarded takes at most a byte budget,
 * so a runtime that writes without pause cannot hold the session's loop. DVD and Blu-ray
 * runtimes speak the same protocol with the differences each check names.
 */
final class DiscMenuRuntimeProcess
{
    public const string EXECUTABLE = '/usr/bin/baander-disc-menu';
    public const int HEADER_BYTES = 65_536;
    public const int CELL_BYTES = 1_048_576;
    public const int OVERLAY_BYTES = 2_097_152;
    /**
     * The error messages the shipped runtimes send. The runtime's output is the disc's to forge,
     * so a member sees an error message only when it is one of these.
     */
    public const array FAILURES = [
        'command exceeded its length limit',
        'menu graphics could not be composed',
        'menu overlay could not be encoded within its size limit',
        'menu presentation exceeded its size limit',
        'navigation exceeded its read budget before a stable menu',
        'navigation read failed',
        'navigation reported a fatal error',
        'navigation selected a playlist that cannot be read',
        'the backup is encrypted',
    ];
    /** What a warning log keeps of the runtime's text: the newest bytes. */
    public const int LOGGED_TEXT_BYTES = 4096;

    private const int ERROR_TAIL_BYTES = 65_536;
    private const int READ_CHUNK_BYTES = 1_048_576;
    private const int READ_BUDGET_BYTES = 4_194_304;
    /**
     * A writing runtime refills the pipe within microseconds of a read, but the pipe holds only
     * 64 KiB: a read keeps following the output while it arrives within this idle wait, up to the
     * budget or the follow time, so a 50 ms encode poll moves more than one pipe buffer.
     */
    private const int FOLLOW_IDLE_MICROSECONDS = 5_000;
    private const int FOLLOW_NANOSECONDS = 20_000_000;
    private const int PENDING_INPUT_BYTES = 65_536;
    private const int STOP_GRACE_NANOSECONDS = 2_000_000_000;
    private const int COORDINATE_LIMIT = 4096;
    /** Buttons per overlay: a DVD menu holds at most 36, a Blu-ray page draws at most 255 objects. */
    private const int DVD_BUTTON_LIMIT = 63;
    private const int BLURAY_BUTTON_LIMIT = 255;
    /** Seconds an incomplete message may go without a new byte; the runtime writes each message at once. */
    private const int MESSAGE_PROGRESS_NANOSECONDS = 15_000_000_000;
    private const int PRESENTATION_CELL_LIMIT = 4096;
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
    private const string COMMAND_PATTERN = '/\A(?:key (?:up|down|left|right|enter)|(?:pointer|activate) [0-9]{1,4} [0-9]{1,4}'
        . '|menu (?:root|title|chapter|audio|subtitle)(?: (?:0|[1-9][0-9]{0,4}) [0-9]{1,5}\.[0-9]{3})?'
        . '|ended (?:0|[1-9][0-9]{0,4})|popup (?:0|[1-9][0-9]{0,4}) [0-9]{1,5}\.[0-9]{3})\z/D';
    /**
     * Largest stream number a title message may report: a DVD has 8 audio and 32 subpicture
     * streams, a Blu-ray playlist's stream table up to 32 audio and 255 subtitle streams.
     */
    private const array STREAM_LIMITS = ['dvd' => [7, 31], 'bluray' => [31, 254]];
    private const array TITLE_KEYS = ['dvd' => '/\Advd:title:[1-9][0-9]{0,4}\z/D', 'bluray' => '/\Abluray:playlist:[0-9]{5}\z/D'];
    /** DVD titles name ISO 639-1 languages, Blu-ray playlists ISO 639-2 ones. */
    private const array LANGUAGES = ['dvd' => '/\A[a-z]{2}\z/D', 'bluray' => '/\A[a-z]{3}\z/D'];
    private const array NAVIGATIONS = ['activate', 'menu', 'ended', 'still'];

    private string $output = '';
    private ?DiscMenuRuntimeMessage $header = null;
    private int $payloadBytes = 0;
    private string $input = '';
    private bool $outputEnded = false;
    private bool $stopped = false;
    private ?int $exitCode = null;
    /** The runtime's own pid: proc_open receives an argument array, so no shell sits between. */
    private readonly int $pid;
    private readonly OutputTail $errors;

    /** When the newest output byte arrived; an incomplete message must progress from there. */
    private int $lastOutputAt;

    /**
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        private $process,
        private array $pipes,
        private readonly DiscFormat $format,
        private readonly int $messageProgressNanoseconds,
        private readonly int $drainBudgetBytes,
    ) {
        $this->pid = proc_get_status($this->process)['pid'];
        $this->errors = new OutputTail(self::ERROR_TAIL_BYTES);
        $this->lastOutputAt = hrtime(true);
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * The runtime's own process status from `/proc/<pid>/status`: its thread count and the
     * state of its first thread, the one that carries the parent-death signal. Text the
     * parser cannot read counts as no status at all, so a caller never acts on a half-read.
     *
     * @return array{threads: int, state: string}|null
     */
    public function status(): ?array
    {
        $text = @file_get_contents('/proc/' . $this->pid . '/status');

        return $text === false ? null : self::parseStatus($text);
    }

    /**
     * The thread count and the first thread's state word, such as `S` or `Z`, from
     * `/proc/<pid>/status` text. A status file always holds both; anything less is none.
     *
     * @return array{threads: int, state: string}|null
     */
    public static function parseStatus(string $text): ?array
    {
        $state = null;
        $threads = null;
        foreach (explode("\n", $text) as $line) {
            if ($state === null && preg_match('/\AState:\s*(\S+)/', $line, $stateWord) === 1) {
                $state = $stateWord[1];
            } elseif ($threads === null && preg_match('/\AThreads:\s*([0-9]+)/', $line, $count) === 1) {
                $threads = (int) $count[1];
            }
        }

        return $state !== null && $threads !== null ? ['threads' => $threads, 'state' => $state] : null;
    }

    /**
     * Starts the runtime on one backup with nothing of the worker's environment. The runtime opens
     * the backup with `RESOLVE_BENEATH` from the library root. A Blu-ray runtime also takes a
     * private scratch directory, which BD-J titles write to.
     *
     * @param list<string> $command          the runtime executable, after any interpreter that runs it
     * @param string       $relativePath     the backup below the library root, `.` for the root itself
     * @param int          $drainBudgetBytes what one read of the error output, or of output being discarded, takes at most
     */
    public static function start(
        array $command,
        string $libraryRoot,
        string $relativePath,
        DiscFormat $format = DiscFormat::Dvd,
        ?string $scratch = null,
        int $messageProgressNanoseconds = self::MESSAGE_PROGRESS_NANOSECONDS,
        int $drainBudgetBytes = self::READ_BUDGET_BYTES,
    ): self
    {
        if (!str_starts_with($libraryRoot, '/')) {
            throw new DiscMenuFailure('The disc menu could not start.', 'The library root is not absolute.');
        }
        if ($relativePath === '' || str_starts_with($relativePath, '/')) {
            throw new DiscMenuFailure('The disc menu could not start.', 'The backup path is not relative to the library root.');
        }
        $arguments = [$format->value, $libraryRoot, $relativePath];
        if ($format === DiscFormat::Bluray) {
            if ($scratch === null || !str_starts_with($scratch, '/')) {
                throw new DiscMenuFailure('The disc menu could not start.', 'A Blu-ray runtime needs an absolute scratch directory.');
            }
            $arguments[] = $scratch;
        }
        $process = proc_open(
            [...$command, ...$arguments],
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

        return new self($process, $pipes, $format, $messageProgressNanoseconds, $drainBudgetBytes);
    }

    /** Whether a member's command is one the runtime's input grammar admits, on one line. */
    public static function accepts(string $command): bool
    {
        return preg_match(self::COMMAND_PATTERN, $command) === 1;
    }

    /**
     * The complete messages available within the wait, and those of output that keeps arriving
     * right after it.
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
        $messages = $this->drainOutput();
        if (($this->header !== null || $this->output !== '') && hrtime(true) - $this->lastOutputAt > $this->messageProgressNanoseconds) {
            throw self::invalid(sprintf('A message stayed incomplete for %.1f seconds.', $this->messageProgressNanoseconds / 1e9));
        }

        return $messages;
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

    /** What a member sees of an error message from the runtime. */
    public static function failureMessage(string $runtimeMessage): string
    {
        return in_array($runtimeMessage, self::FAILURES, true)
            ? 'The disc menu failed: ' . $runtimeMessage
            : 'The disc menu failed.';
    }

    /**
     * Text from the runtime as a log may hold it: valid UTF-8 without control, format or line
     * separator characters, and with a limit, only its newest bytes up to that limit.
     */
    public static function loggable(string $text, ?int $limit = self::LOGGED_TEXT_BYTES): string
    {
        $scrubbed = mb_scrub($text, 'UTF-8')
            |> (static fn (string $valid): string => str_replace(["\r\n", "\n", "\r", "\t"], ' ', $valid))
            |> (static fn (string $spaced): string => (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '?', $spaced));
        if ($limit === null || strlen($scrubbed) <= $limit) {
            return $scrubbed;
        }

        return mb_strcut($scrubbed, strlen($scrubbed) - $limit, $limit, 'UTF-8');
    }

    /**
     * The runtime's standard error read so far, its newest bytes up to the tail's size, for
     * diagnostics only. A runtime that writes more per read than the drain budget leaves the
     * rest waiting in the pipe.
     */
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
        $this->drain($this->pipes[2] ?? null, $this->errors);
    }

    private function discardOutput(): void
    {
        $this->drainErrors();
        $this->drain($this->pipes[1] ?? null, null);
    }

    /**
     * Reads what the stream holds, up to the drain budget, into the tail or nowhere. A writer
     * that refills the pipe as fast as it is read would otherwise keep the caller here.
     *
     * @param resource|null $stream
     */
    private function drain($stream, ?OutputTail $tail): void
    {
        $budget = $this->drainBudgetBytes;
        while (is_resource($stream) && $budget > 0) {
            $chunk = fread($stream, min(self::READ_CHUNK_BYTES, $budget));
            if ($chunk === false || $chunk === '') {
                return;
            }
            $budget -= strlen($chunk);
            $tail?->append($chunk);
        }
    }

    /** @return list<DiscMenuRuntimeMessage> */
    private function drainOutput(): array
    {
        $stdout = $this->pipes[1] ?? null;
        $messages = [];
        $budget = self::READ_BUDGET_BYTES;
        $followUntil = hrtime(true) + self::FOLLOW_NANOSECONDS;
        while (is_resource($stdout) && $budget > 0) {
            $chunk = fread($stdout, min(self::READ_CHUNK_BYTES, $budget));
            if ($chunk === false || $chunk === '') {
                $this->outputEnded = feof($stdout);
                if ($this->outputEnded || $budget === self::READ_BUDGET_BYTES || hrtime(true) >= $followUntil
                    || !self::readableWithin($stdout, self::FOLLOW_IDLE_MICROSECONDS)
                ) {
                    break;
                }
                continue;
            }
            $budget -= strlen($chunk);
            $this->output .= $chunk;
            $this->lastOutputAt = hrtime(true);
            array_push($messages, ...$this->parse());
        }

        return $messages;
    }

    /** @param resource $stream */
    private static function readableWithin($stream, int $microseconds): bool
    {
        $read = [$stream];
        $write = null;
        $except = null;

        return (int) @stream_select($read, $write, $except, 0, $microseconds) > 0;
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
                $message = $this->decode(substr($this->output, 0, $newline));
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

    private function decode(string $line): DiscMenuRuntimeMessage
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
            'ready' => ($fields['protocol'] ?? null) === 1 && ($fields['format'] ?? null) === $this->format->value,
            'cell' => self::integerIn($fields['cell'] ?? null, 1, PHP_INT_MAX)
                && self::integerIn($fields['bytes'] ?? null, 1, self::CELL_BYTES),
            'presentation' => self::validPresentation($fields),
            'overlay' => $this->validOverlay($fields),
            'navigate' => in_array($fields['reason'] ?? null, self::NAVIGATIONS, true),
            'title' => $this->validTitle($fields),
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
            && in_array($fields['container'] ?? null, [null, 'mpeg', 'mpegts'], true)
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

    /**
     * A Blu-ray overlay may open or close a pop-up menu, with `popup`.
     *
     * @param array<string, mixed> $fields
     */
    private function validOverlay(array $fields): bool
    {
        $buttons = $fields['buttons'] ?? null;
        $limit = $this->format === DiscFormat::Bluray ? self::BLURAY_BUTTON_LIMIT : self::DVD_BUTTON_LIMIT;

        return self::integerIn($fields['presentation'] ?? null, 0, PHP_INT_MAX)
            && self::integerIn($fields['button'] ?? null, 0, $limit)
            && self::integerIn($fields['width'] ?? null, 1, self::COORDINATE_LIMIT)
            && self::integerIn($fields['height'] ?? null, 1, self::COORDINATE_LIMIT)
            && self::integerIn($fields['bytes'] ?? null, 1, self::OVERLAY_BYTES)
            && self::integerIn($fields['actionBytes'] ?? 0, 0, self::OVERLAY_BYTES)
            && in_array($fields['popup'] ?? null, [null, true, false], true)
            && ($this->format === DiscFormat::Bluray || !array_key_exists('popup', $fields))
            && is_array($buttons)
            && array_is_list($buttons)
            && count($buttons) <= $limit
            && array_all($buttons, static fn (mixed $button): bool => self::validButton($button, $limit));
    }

    private static function validButton(mixed $button, int $limit): bool
    {
        return is_array($button)
            && self::integerIn($button['number'] ?? null, 1, $limit)
            && array_all(
                ['x1', 'y1', 'x2', 'y2'],
                static fn (string $edge): bool => self::integerIn($button[$edge] ?? null, 0, self::COORDINATE_LIMIT),
            );
    }

    /**
     * The title number, title time and stream numbers are optional; a stream number of -1 means
     * no stream is active. Title keys and language codes follow the disc format.
     *
     * @param array<string, mixed> $fields
     */
    private function validTitle(array $fields): bool
    {
        $format = $this->format->value;
        $language = static fn (mixed $code): bool => $code === null || (is_string($code) && preg_match(self::LANGUAGES[$format], $code) === 1);
        $optional = static fn (string $field, callable $valid): bool => !array_key_exists($field, $fields) || $valid($fields[$field]);
        [$audioLimit, $subtitleLimit] = self::STREAM_LIMITS[$format];

        return is_string($fields['titleKey'] ?? null)
            && preg_match(self::TITLE_KEYS[$format], $fields['titleKey']) === 1
            && self::integerIn($fields['chapter'] ?? null, 0, 999)
            && $language($fields['audioLanguage'] ?? null)
            && $language($fields['subtitleLanguage'] ?? null)
            && $optional('title', static fn (mixed $title): bool => self::integerIn($title, DiscMenuControl::MIN_TITLE, DiscMenuControl::MAX_TITLE))
            && $optional('seconds', static fn (mixed $seconds): bool => self::numberIn($seconds, 0, DiscMenuControl::MAX_SECONDS))
            && $optional('audio', static fn (mixed $stream): bool => self::integerIn($stream, -1, $audioLimit))
            && $optional('subtitle', static fn (mixed $stream): bool => self::integerIn($stream, -1, $subtitleLimit));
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
