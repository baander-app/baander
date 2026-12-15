<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Shared\Domain\ValueObject\DiscFormat;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuFailure;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeMessage;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DiscMenuRuntimeProcessTest extends TestCase
{
    public const string PNG = "\x89PNG\r\n\x1a\n" . 'overlay-pixels';
    /** The scenario file's name in its directory, which a test passes as the backup's relative path. */
    public const string BACKUP = 'Film Disc.iso';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-disc-menu-runtime-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** @return list<string> */
    public static function command(): array
    {
        return [PHP_BINARY, __DIR__ . '/fake-disc-menu-runtime.php'];
    }

    /** @param list<array<string, mixed>> $steps */
    public static function scenario(string $directory, array $steps): string
    {
        $path = $directory . '/' . self::BACKUP;
        file_put_contents($path, json_encode($steps, JSON_THROW_ON_ERROR));

        return $path;
    }

    /** @return list<array<string, mixed>> the fake runtime's start, command and end-of-input records */
    public static function log(string $scenario): array
    {
        $lines = is_file($scenario . '.log') ? file($scenario . '.log', FILE_IGNORE_NEW_LINES) : [];

        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines ?: []);
    }

    public function testReadsEveryProtocolMessageWithItsPayloadInAFreshEnvironment(): void
    {
        $cell = str_repeat('c', DiscMenuRuntimeProcess::CELL_BYTES);
        $scenario = self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']],
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => $cell],
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => 'tail'],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '16:9', 'cells' => [1]]],
            ['send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 2, 'buttons' => [['number' => 1, 'x1' => 10, 'y1' => 20, 'x2' => 110, 'y2' => 60], ['number' => 2, 'x1' => 10, 'y1' => 80, 'x2' => 110, 'y2' => 120]], 'width' => 720, 'height' => 480], 'payload64' => base64_encode(self::PNG)],
            ['send' => ['type' => 'ignored', 'command' => 'key left']],
            ['send' => ['type' => 'navigate', 'reason' => 'activate']],
            ['send' => ['type' => 'title', 'titleKey' => 'dvd:title:2', 'title' => 2, 'chapter' => 3, 'seconds' => 0.5, 'audio' => 0, 'audioLanguage' => 'en', 'subtitle' => -1, 'subtitleLanguage' => null]],
            ['send' => ['type' => 'error', 'message' => 'navigation read failed']],
            ['send' => ['type' => 'stopped']],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        try {
            $messages = $this->readUntil($runtime, static fn (array $messages): bool => count($messages) >= 10);
        } finally {
            $runtime->stop();
        }

        self::assertSame(
            ['ready', 'cell', 'cell', 'presentation', 'overlay', 'ignored', 'navigate', 'title', 'error', 'stopped'],
            array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $messages),
        );
        self::assertSame($cell, $messages[1]->payload);
        self::assertSame('tail', $messages[2]->payload);
        self::assertSame([1], $messages[3]->integers('cells'));
        self::assertSame(self::PNG, $messages[4]->payload);
        self::assertSame(2, $messages[4]->integer('button'));
        self::assertSame(80, $messages[4]->buttons()[1]->y1);
        self::assertSame('dvd:title:2', $messages[7]->text('titleKey'));
        self::assertNull($messages[7]->optionalText('subtitleLanguage'));
        $start = self::log($scenario)[0];
        self::assertSame(['dvd', $this->directory, 'Film Disc.iso'], $start['arguments']);
        self::assertSame(['PATH' => '/usr/bin:/bin'], $start['environment']);
    }

    public function testOneReadFollowsOutputThatKeepsArrivingPastAPipeBuffer(): void
    {
        // Each cell is four 64 KiB pipe buffers; the runtime writes them all at once.
        $cell = str_repeat('c', 262_144);
        self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']],
            ['send' => ['type' => 'cell', 'cell' => 1], 'payload' => $cell],
            ['send' => ['type' => 'cell', 'cell' => 2], 'payload' => $cell],
            ['send' => ['type' => 'cell', 'cell' => 3], 'payload' => $cell],
            ['await' => 1],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        $messages = [];
        $reads = 0;
        try {
            while (count($messages) < 4 && $reads < 50) {
                array_push($messages, ...$runtime->read(1.0));
                ++$reads;
            }
        } finally {
            $runtime->stop();
        }

        self::assertSame(
            ['ready', 'cell', 'cell', 'cell'],
            array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $messages),
        );
        self::assertLessThanOrEqual(
            4,
            $reads,
            'An encode polls the runtime once per 50 ms, so a read that stops at the first empty pipe moves one buffer per poll.',
        );
    }

    public function testAnOverlayCarriesItsActionImageAfterTheHighlightImage(): void
    {
        $action = "\x89PNG\r\n\x1a\n" . 'activated-pixels';
        self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']],
            [
                'send' => [
                    'type' => 'overlay',
                    'presentation' => 1,
                    'button' => 1,
                    'buttons' => [['number' => 1, 'x1' => 10, 'y1' => 20, 'x2' => 110, 'y2' => 60]],
                    'width' => 720,
                    'height' => 480,
                    'bytes' => strlen(self::PNG),
                    'actionBytes' => strlen($action),
                ],
                'payload64' => base64_encode(self::PNG . $action),
            ],
            ['send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => [], 'width' => 720, 'height' => 480, 'actionBytes' => 0], 'payload64' => base64_encode(self::PNG)],
            ['send' => ['type' => 'presentation', 'sequence' => 2, 'mode' => 'still', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1], 'stillSeconds' => 4.5]],
            ['send' => ['type' => 'presentation', 'sequence' => 3, 'mode' => 'still', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1], 'stillSeconds' => null]],
            ['send' => ['type' => 'ignored', 'command' => 'key left']],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        try {
            $messages = $this->readUntil($runtime, static fn (array $messages): bool => count($messages) >= 6);
        } finally {
            $runtime->stop();
        }

        self::assertSame(
            ['ready', 'overlay', 'overlay', 'presentation', 'presentation', 'ignored'],
            array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $messages),
        );
        self::assertSame([self::PNG, $action], [$messages[1]->payload, $messages[1]->actionPayload]);
        self::assertSame([self::PNG, ''], [$messages[2]->payload, $messages[2]->actionPayload]);
        self::assertSame([4.5, null], [$messages[3]->optionalNumber('stillSeconds'), $messages[4]->optionalNumber('stillSeconds')]);
        self::assertSame('key left', $messages[5]->text('command'));
    }

    public function testABluRayRuntimeTakesItsScratchAndSpeaksTheProtocolWithItsDifferences(): void
    {
        $buttons = array_map(static fn (int $number): array => ['number' => $number, 'x1' => 0, 'y1' => 0, 'x2' => 10, 'y2' => 10], range(1, 100));
        $scenario = self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'bluray', 'libbluray' => '1.3.4', 'bdj' => true]],
            ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'still', 'domain' => 'menu', 'width' => 1920, 'height' => 1080, 'aspect' => '16:9', 'container' => 'mpegts', 'stillSeconds' => 2.5, 'cells' => [1]]],
            ['send' => ['type' => 'overlay', 'presentation' => 0, 'button' => 0, 'buttons' => $buttons, 'width' => 1920, 'height' => 1080, 'actionBytes' => 0, 'popup' => true], 'payload64' => base64_encode(self::PNG)],
            ['send' => ['type' => 'navigate', 'reason' => 'ended']],
            ['send' => ['type' => 'navigate', 'reason' => 'still']],
            ['send' => ['type' => 'title', 'titleKey' => 'bluray:playlist:00000', 'title' => 0, 'chapter' => 1, 'seconds' => 1.25, 'audio' => 31, 'audioLanguage' => 'eng', 'subtitle' => 254, 'subtitleLanguage' => 'spa']],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP, DiscFormat::Bluray, $this->directory . '/scratch');
        try {
            $messages = $this->readUntil($runtime, static fn (array $messages): bool => count($messages) >= 6);
        } finally {
            $runtime->stop();
        }

        self::assertSame(
            ['ready', 'presentation', 'overlay', 'navigate', 'navigate', 'title'],
            array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $messages),
        );
        self::assertSame(['mpegts', 2.5], [$messages[1]->optionalText('container'), $messages[1]->optionalNumber('stillSeconds')]);
        self::assertSame([true, 100], [$messages[2]->optionalBoolean('popup'), count($messages[2]->buttons())]);
        self::assertSame(['bluray:playlist:00000', 0, 'eng'], [$messages[5]->text('titleKey'), $messages[5]->integer('title'), $messages[5]->text('audioLanguage')]);
        self::assertSame(['bluray', $this->directory, 'Film Disc.iso', $this->directory . '/scratch'], self::log($scenario)[0]['arguments']);
    }

    public function testABluRayRuntimeNeedsAnAbsoluteScratch(): void
    {
        $this->expectException(DiscMenuFailure::class);

        DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP, DiscFormat::Bluray, 'scratch');
    }

    #[DataProvider('unconfinedBackups')]
    public function testABackupTheRuntimeCannotOpenBeneathAnAbsoluteRootIsRefusedBeforeItStarts(
        string $libraryRoot,
        string $relativePath,
        string $diagnostics,
    ): void {
        try {
            DiscMenuRuntimeProcess::start(self::command(), $libraryRoot, $relativePath);
            self::fail('The runtime started.');
        } catch (DiscMenuFailure $failure) {
            self::assertSame(['The disc menu could not start.', $diagnostics], [$failure->getMessage(), $failure->diagnostics]);
        }
    }

    /** @return iterable<string, array{string, string, string}> the library root, the backup's relative path, the diagnostics */
    public static function unconfinedBackups(): iterable
    {
        yield 'relative library root' => ['library', 'Film/Film Disc.iso', 'The library root is not absolute.'];
        yield 'empty relative path' => ['/media/library', '', 'The backup path is not relative to the library root.'];
        yield 'absolute relative path' => ['/media/library', '/media/library/Film/Film Disc.iso', 'The backup path is not relative to the library root.'];
    }

    /** @param list<array<string, mixed>> $steps */
    #[DataProvider('formatViolations')]
    public function testAMessageOfTheOtherFormatFailsTheSession(DiscFormat $format, array $steps): void
    {
        $ready = ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => $format->value]];
        self::scenario($this->directory, [$ready, ...$steps]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP, $format, $this->directory . '/scratch');
        try {
            $this->readUntil($runtime, static fn (): bool => false);
            self::fail('The runtime output was accepted.');
        } catch (DiscMenuFailure $failure) {
            self::assertStringContainsString('invalid fields', $failure->diagnostics);
        } finally {
            $runtime->stop();
        }
    }

    /** @return iterable<string, array{DiscFormat, list<array<string, mixed>>}> */
    public static function formatViolations(): iterable
    {
        $title = static fn (string $key, ?string $language): array => ['send' => ['type' => 'title', 'titleKey' => $key, 'chapter' => 1, 'audioLanguage' => $language, 'subtitleLanguage' => null]];
        yield 'a DVD ready on a Blu-ray runtime' => [DiscFormat::Bluray, [['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd']]]];
        yield 'a DVD title on a Blu-ray runtime' => [DiscFormat::Bluray, [$title('dvd:title:1', null)]];
        yield 'a two-letter language from a Blu-ray runtime' => [DiscFormat::Bluray, [$title('bluray:playlist:00001', 'en')]];
        yield 'a three-letter language from a DVD runtime' => [DiscFormat::Dvd, [$title('dvd:title:1', 'eng')]];
        yield 'a short playlist key' => [DiscFormat::Bluray, [$title('bluray:playlist:1', null)]];
        yield 'a pop-up from a DVD runtime' => [DiscFormat::Dvd, [[
            'send' => ['type' => 'overlay', 'presentation' => 0, 'button' => 0, 'buttons' => [], 'width' => 720, 'height' => 480, 'popup' => true],
            'payload64' => base64_encode(self::PNG),
        ]]];
        yield 'a cell container of another kind' => [DiscFormat::Bluray, [[
            'send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'once', 'domain' => 'menu', 'width' => 1920, 'height' => 1080, 'aspect' => '16:9', 'container' => 'matroska', 'cells' => [1]],
        ]]];
        yield 'an unknown navigation' => [DiscFormat::Dvd, [['send' => ['type' => 'navigate', 'reason' => 'jump']]]];
    }

    public function testAMessageThatStopsProgressingFailsTheSession(): void
    {
        self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd']],
            ['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 100], 'payload' => 'abc'],
            ['await' => 1],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP, messageProgressNanoseconds: 300_000_000);
        $started = hrtime(true);
        try {
            $this->readUntil($runtime, static fn (): bool => false);
            self::fail('The stalled message was accepted.');
        } catch (DiscMenuFailure $failure) {
            self::assertStringContainsString('stayed incomplete', $failure->diagnostics);
        } finally {
            $runtime->stop();
        }

        self::assertLessThan(3.0, (hrtime(true) - $started) / 1e9);
    }

    public function testCommandsGoOutAsSingleLinesAndStopReapsTheRuntime(): void
    {
        $scenario = self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']],
            ['await' => 2],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        $this->readUntil($runtime, static fn (array $messages): bool => $messages !== []);
        $runtime->send('key down');
        $runtime->send('pointer 120 64');
        $deadline = hrtime(true) + 5_000_000_000;
        while (count(self::log($scenario)) < 3 && hrtime(true) < $deadline) {
            $runtime->read(0.02);
        }
        $runtime->stop();

        $log = self::log($scenario);
        self::assertSame(
            [['command' => 'key down'], ['command' => 'pointer 120 64'], ['command' => 'stop']],
            array_slice($log, 1),
        );
        self::assertDirectoryDoesNotExist('/proc/' . $log[0]['pid']);
        self::assertSame(0, $runtime->exitCode());
    }

    public function testStopKillsARuntimeThatIgnoresItAfterTheGracePeriod(): void
    {
        $scenario = self::scenario($this->directory, [['hang' => true]]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        $deadline = hrtime(true) + 5_000_000_000;
        while (self::log($scenario) === [] && hrtime(true) < $deadline) {
            usleep(10_000);
        }
        $started = hrtime(true);
        $runtime->stop();

        self::assertLessThan(4.0, (hrtime(true) - $started) / 1e9);
        self::assertDirectoryDoesNotExist('/proc/' . self::log($scenario)[0]['pid']);
        self::assertSame(128 + SIGKILL, $runtime->exitCode());
    }

    public function testAnExitShowsAsClosedOutputWithTheErrorTail(): void
    {
        self::scenario($this->directory, [
            ['stderr' => "Disc menu failed: cannot enforce disc source confinement\n"],
            ['exit' => 1],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        $deadline = hrtime(true) + 5_000_000_000;
        while (!$runtime->exited() && hrtime(true) < $deadline) {
            self::assertSame([], $runtime->read(0.02));
        }
        $runtime->stop();

        self::assertTrue($runtime->exited());
        self::assertStringContainsString('cannot enforce disc source confinement', $runtime->errorTail());
        self::assertSame(1, $runtime->exitCode());
    }

    public function testOneErrorReadTakesAtMostItsBudget(): void
    {
        self::scenario($this->directory, [
            ['stderr' => str_repeat('e', 60_000)],
            ['exit' => 0],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP, drainBudgetBytes: 4096);
        try {
            // Until it is reaped, the exited runtime's whole error output waits in the pipe.
            $deadline = hrtime(true) + 5_000_000_000;
            while (($runtime->status()['state'] ?? null) !== 'Z' && hrtime(true) < $deadline) {
                usleep(10_000);
            }
            $first = strlen($runtime->errorTail());
            $second = strlen($runtime->errorTail());
        } finally {
            $runtime->stop();
        }

        self::assertSame(4096, $first);
        self::assertSame(8192, $second, 'The next read takes the next budget.');
    }

    /** @param list<array<string, mixed>> $steps */
    #[DataProvider('protocolViolations')]
    public function testAMessageOutsideTheProtocolFailsTheSession(array $steps, string $reason): void
    {
        self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']],
            ...$steps,
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        try {
            $this->readUntil($runtime, static fn (): bool => false);
            self::fail('The runtime output was accepted.');
        } catch (DiscMenuFailure $failure) {
            self::assertSame('The disc menu sent an invalid message.', $failure->getMessage());
            self::assertStringContainsString($reason, $failure->diagnostics);
        } finally {
            $runtime->stop();
        }
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string}> */
    public static function protocolViolations(): iterable
    {
        yield 'cell payload over 1 MiB' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => DiscMenuRuntimeProcess::CELL_BYTES + 1], 'payload' => 'x']],
            'A cell message has invalid fields.',
        ];
        yield 'overlay payload over 2 MiB' => [
            [['send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => [], 'width' => 720, 'height' => 480, 'bytes' => DiscMenuRuntimeProcess::OVERLAY_BYTES + 1], 'payload' => 'x']],
            'A overlay message has invalid fields.',
        ];
        yield 'overlay that is not a PNG' => [
            [['send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => [], 'width' => 720, 'height' => 480], 'payload' => 'GIF89a']],
            'not a PNG image',
        ];
        yield 'malformed JSON' => [[['raw' => "{\"type\":\"cell\",\n"]], 'not valid JSON'];
        yield 'unknown message type' => [[['send' => ['type' => 'subtitle']]], 'The message type subtitle is unknown.'];
        yield 'header without a type' => [[['send' => ['cell' => 1]]], 'has no type'];
        yield 'header over 64 KiB' => [[['raw' => str_repeat('x', DiscMenuRuntimeProcess::HEADER_BYTES + 1)]], 'exceeded its size limit'];
        yield 'payload on a message without one' => [[['send' => ['type' => 'navigate', 'reason' => 'menu'], 'payload' => 'x']], 'A navigate message has invalid fields.'];
        yield 'another protocol version' => [[['send' => ['type' => 'ready', 'protocol' => 2, 'format' => 'dvd']]], 'A ready message has invalid fields.'];
        yield 'unknown presentation mode' => [
            [['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'forever', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1]]]],
            'A presentation message has invalid fields.',
        ];
        yield 'title key of another format' => [
            [['send' => ['type' => 'title', 'titleKey' => 'bluray:playlist:00800', 'chapter' => 1, 'audioLanguage' => null, 'subtitleLanguage' => null]]],
            'A title message has invalid fields.',
        ];
        yield 'action image that is not a PNG' => [
            [[
                'send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => [], 'width' => 720, 'height' => 480, 'bytes' => strlen(self::PNG), 'actionBytes' => 6],
                'payload64' => base64_encode(self::PNG . 'GIF89a'),
            ]],
            'not a PNG image',
        ];
        yield 'action image over 2 MiB' => [
            [[
                'send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => [], 'width' => 720, 'height' => 480, 'actionBytes' => DiscMenuRuntimeProcess::OVERLAY_BYTES + 1],
                'payload64' => base64_encode(self::PNG),
            ]],
            'A overlay message has invalid fields.',
        ];
        yield 'action image on a cell' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'actionBytes' => 1], 'payload' => 'x']],
            'A cell message has invalid fields.',
        ];
        yield 'negative still time' => [
            [['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'still', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => [1], 'stillSeconds' => -1]]],
            'A presentation message has invalid fields.',
        ];
        yield 'audio stream beyond the disc limit' => [
            [['send' => ['type' => 'title', 'titleKey' => 'dvd:title:1', 'title' => 1, 'chapter' => 1, 'audio' => 8, 'audioLanguage' => null, 'subtitleLanguage' => null]]],
            'A title message has invalid fields.',
        ];
        yield 'title time that is not a number' => [
            [['send' => ['type' => 'title', 'titleKey' => 'dvd:title:1', 'title' => 1, 'chapter' => 1, 'seconds' => '12.5', 'audioLanguage' => null, 'subtitleLanguage' => null]]],
            'A title message has invalid fields.',
        ];
    }

    public function testOnlyTheRuntimeInputGrammarIsForwarded(): void
    {
        $accepted = [
            'key up',
            'key enter',
            'pointer 0 0',
            'activate 719 479',
            'menu root',
            'menu subtitle',
            'menu root 1 3825.200',
            'menu title 99999 86400.000',
            'menu root 0 1.000',
            'ended 0',
            'popup 0 12.500',
            'popup 800 3825.200',
            'ended 1',
            'ended 12',
        ];
        foreach ($accepted as $command) {
            self::assertTrue(DiscMenuRuntimeProcess::accepts($command), $command);
        }
        $refused = [
            'stop',
            "key up\nstop",
            'key up ',
            'pointer 1 2 3',
            'pointer -1 2',
            'activate 12345 1',
            'menu angle',
            '',
            'menu root 1',
            'menu root 01 1.000',
            'menu root 1 1.5',
            'menu root 1 -1.000',
            'ended',
            'ended 01',
            'ended 1 2',
            'popup 1',
            'popup 1 2.5',
            'popup root 1 2.500',
        ];
        foreach ($refused as $command) {
            self::assertFalse(DiscMenuRuntimeProcess::accepts($command), $command);
        }
    }

    public function testTheStatusParserReadsTheThreadCountAndTheFirstThreadsStateFromProcText(): void
    {
        $running = "Name:\tbaander-disc-menu\nUmask:\t0022\nState:\tR (running)\nTgid:\t4242\n"
            . "Pid:\t4242\nPPid:\t711\nThreads:\t164\nCores_allowed:\t2\n";
        $sleeping = "Name:\tphp\nUmask:\t0022\nState:\tS (sleeping)\nPid:\t31\nThreads:\t1\n";
        // A process whose whole group has exited awaits its reaper as a zombie first thread.
        $zombie = "Name:\tbaander-disc-menu\nUmask:\t0022\nState:\tZ (zombie)\nThreads:\t1\n";

        self::assertSame(['threads' => 164, 'state' => 'R'], DiscMenuRuntimeProcess::parseStatus($running));
        self::assertSame(['threads' => 1, 'state' => 'S'], DiscMenuRuntimeProcess::parseStatus($sleeping));
        self::assertSame(['threads' => 1, 'state' => 'Z'], DiscMenuRuntimeProcess::parseStatus($zombie));
        self::assertNull(DiscMenuRuntimeProcess::parseStatus("Name:\tphp\nState:\tS (sleeping)\n"), 'A count is missing.');
        self::assertNull(DiscMenuRuntimeProcess::parseStatus("Name:\tphp\nThreads:\t2\n"), 'A state is missing.');
        self::assertNull(DiscMenuRuntimeProcess::parseStatus(''), 'No status at all.');
    }

    public function testTheRuntimeReportsItsOwnStatusWhileItRunsAndNoneOnceItIsReaped(): void
    {
        self::scenario($this->directory, [
            ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']],
            ['await' => 1],
        ]);
        $runtime = DiscMenuRuntimeProcess::start(self::command(), $this->directory, self::BACKUP);
        try {
            $status = $runtime->status();
        } finally {
            $runtime->stop();
        }

        self::assertNotNull($status);
        self::assertSame(1, $status['threads'], 'The stand-in runs as one thread.');
        self::assertContains($status['state'], ['R', 'S', 'D'], 'The runtime is alive while it waits for input.');
        self::assertNull($runtime->status(), 'A reaped runtime has no status to read.');
    }

    /**
     * @param callable(list<DiscMenuRuntimeMessage>): bool $done
     *
     * @return list<DiscMenuRuntimeMessage>
     */
    private function readUntil(DiscMenuRuntimeProcess $runtime, callable $done): array
    {
        $messages = [];
        $deadline = hrtime(true) + 5_000_000_000;
        while (!$done($messages) && !$runtime->exited() && hrtime(true) < $deadline) {
            array_push($messages, ...$runtime->read(0.02));
        }

        return $messages;
    }
}
