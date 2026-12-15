<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\InMemoryDiscTitleVideoLookup;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuExecutor;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuFailure;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeMessage;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuRuntimeProcess;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Runtime output that breaks the menu protocol's framing or bounds. Every case ends in a
 * defined outcome within a bounded wait: the reader refuses the message, or the session loop
 * fails or stops the session.
 */
final class DiscMenuRuntimeMalformedMessageTest extends TestCase
{
    private const array READY = ['send' => ['type' => 'ready', 'protocol' => 1, 'format' => 'dvd', 'libdvdnav' => '6.1.1']];
    private const array STOPPED = ['send' => ['type' => 'stopped']];
    private const float WAIT_SECONDS = 5.0;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-disc-menu-malformed-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/library/Film', 0700, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /** @param list<array<string, mixed>> $steps */
    #[DataProvider('malformedOutput')]
    public function testMalformedOutputIsRefusedWhileTheRuntimeStillRuns(array $steps, string $reason): void
    {
        $runtime = $this->runtime([self::READY, ...$steps]);
        $started = hrtime(true);
        try {
            $this->readUntilRefused($runtime);
            self::fail('The runtime output was accepted.');
        } catch (DiscMenuFailure $failure) {
            self::assertSame('The disc menu sent an invalid message.', $failure->getMessage());
            self::assertStringContainsString($reason, $failure->diagnostics);
            self::assertFalse($runtime->exited(), 'The refusal comes from the output, not from an exit.');
        } finally {
            $runtime->stop();
        }
        self::assertLessThan(self::WAIT_SECONDS, (hrtime(true) - $started) / 1e9);
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string}> */
    public static function malformedOutput(): iterable
    {
        // The surplus length swallows the start of the next header; the rest is not JSON.
        yield 'declared length longer than the payload' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 10], 'payload' => 'abc'], self::STOPPED],
            'not valid JSON',
        ];
        // The undeclared bytes become the start of the next header.
        yield 'declared length shorter than the payload' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 2], 'payload' => 'abcdef'], self::STOPPED],
            'not valid JSON',
        ];
        yield 'empty cell payload' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 0]], self::STOPPED],
            'A cell message has invalid fields.',
        ];
        yield 'negative overlay length' => [
            [['send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => [], 'width' => 720, 'height' => 480, 'bytes' => -1]], self::STOPPED],
            'A overlay message has invalid fields.',
        ];
        yield 'cell length given as text' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => '3'], 'payload' => 'abc']],
            'A cell message has invalid fields.',
        ];
        yield 'payload length on a title' => [
            [['send' => ['type' => 'title', 'titleKey' => 'dvd:title:1', 'chapter' => 1, 'audioLanguage' => null, 'subtitleLanguage' => null], 'payload' => 'x']],
            'A title message has invalid fields.',
        ];
        yield 'header one byte over its limit' => [
            [['send' => ['type' => 'error', 'message' => str_repeat('m', self::errorPadding() + 1)]]],
            'exceeded its size limit',
        ];
        yield 'header over its limit across separate writes' => [
            [['raw' => str_repeat('x', 40_000)], ['stderr' => ''], ['raw' => str_repeat('x', 30_000)]],
            'exceeded its size limit',
        ];
        yield 'header nested beyond the depth limit' => [
            [['raw' => '{"type":"error","message":"x","nested":[[[[[[[[1]]]]]]]]}' . "\n"]],
            'not valid JSON',
        ];
        // The scenario file is JSON and cannot hold the byte as text: the cell declares one byte,
        // so the rest of its encoded payload arrives as the next header.
        yield 'header that is not UTF-8' => [
            [['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 1], 'payload64' => base64_encode("c{\"type\":\"error\",\"message\":\"\xff\"}\n")]],
            'not valid JSON',
        ];
        yield 'header that is a list' => [[['raw' => "[\"ready\", 1]\n"]], 'has no type'];
        yield 'numeric type' => [[['send' => ['type' => 7]]], 'has no type'];
        $buttons = array_map(self::button(...), range(1, 64));
        yield 'overlay with more buttons than a menu holds' => [
            [self::overlay($buttons)],
            'A overlay message has invalid fields.',
        ];
        yield 'overlay button outside the frame bound' => [
            [self::overlay([['number' => 1, 'x1' => 0, 'y1' => 0, 'x2' => 4097, 'y2' => 10]])],
            'A overlay message has invalid fields.',
        ];
        yield 'overlay button without a number' => [
            [self::overlay([['number' => 0, 'x1' => 0, 'y1' => 0, 'x2' => 10, 'y2' => 10]])],
            'A overlay message has invalid fields.',
        ];
        yield 'presentation with more cells than its bound' => [
            [self::presentation(array_fill(0, 4097, 1))],
            'A presentation message has invalid fields.',
        ];
        yield 'presentation without cells' => [[self::presentation([])], 'A presentation message has invalid fields.'];
    }

    public function testAnUnknownTypeIsNamedInTheDiagnosticsOnlyUpToItsBound(): void
    {
        $runtime = $this->runtime([self::READY, ['send' => ['type' => str_repeat('z', 300)]]]);
        try {
            $this->readUntilRefused($runtime);
            self::fail('An unknown message type was accepted.');
        } catch (DiscMenuFailure $failure) {
            self::assertStringContainsString('The message type ' . str_repeat('z', 64) . ' is unknown.', $failure->diagnostics);
        } finally {
            $runtime->stop();
        }
    }

    public function testAHeaderAndAnOverlayAtTheirExactLimitsAreAccepted(): void
    {
        $png = DiscMenuRuntimeProcessTest::PNG;
        $overlay = $png . str_repeat("\0", DiscMenuRuntimeProcess::OVERLAY_BYTES - strlen($png));
        $runtime = $this->runtime([
            self::READY,
            ['send' => ['type' => 'error', 'message' => str_repeat('m', self::errorPadding())]],
            [...self::overlay([self::button(1)]), 'payload64' => base64_encode($overlay)],
            self::STOPPED,
        ]);
        try {
            $messages = $this->readMessages($runtime, 4);
        } finally {
            $runtime->stop();
        }

        self::assertSame(['ready', 'error', 'overlay', 'stopped'], array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $messages));
        self::assertSame(self::errorPadding(), strlen($messages[1]->text('message')));
        self::assertSame($overlay, $messages[2]->payload);
    }

    public function testARuntimeThatExitsMidPayloadClosesItsOutputWithoutAMessage(): void
    {
        $runtime = $this->runtime([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 100], 'payload' => 'abc'],
            ['exit' => 0],
        ]);
        $messages = [];
        $deadline = hrtime(true) + (int) (self::WAIT_SECONDS * 1e9);
        while (!$runtime->exited() && hrtime(true) < $deadline) {
            array_push($messages, ...$runtime->read(0.02));
        }
        $runtime->stop();

        self::assertTrue($runtime->exited());
        self::assertSame(['ready'], array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $messages));
        self::assertSame(0, $runtime->exitCode());
    }

    public function testAPayloadCutWhileTheRuntimeRunsKeepsEveryReadWithinItsWait(): void
    {
        $runtime = $this->runtime([
            self::READY,
            ['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 100], 'payload' => 'abc'],
            ['await' => 1],
        ]);
        try {
            self::assertSame(['ready'], array_map(static fn (DiscMenuRuntimeMessage $message): string => $message->type, $this->readMessages($runtime, 1)));
            for ($poll = 0; $poll < 5; ++$poll) {
                $started = hrtime(true);
                self::assertSame([], $runtime->read(0.05));
                self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
            }
            self::assertFalse($runtime->exited());
        } finally {
            $runtime->stop();
        }
        self::assertSame(0, $runtime->exitCode(), 'The stop command reached the runtime that waited for input.');
    }

    /** @param list<array<string, mixed>> $steps */
    #[DataProvider('incompletePayloadEndings')]
    public function testAnIncompletePayloadEndsTheSessionThroughTheSessionLoop(array $steps, bool $stopAfterAWhile, string $error): void
    {
        $sessions = new InMemoryDiscMenuSessionStore();
        $files = new TemporaryDiscMenuFiles($this->directory . '/sessions');
        $claim = new DiscMenuSessionClaim(Uuid::generate(), 'media-token', Uuid::generate(), new PublicId());
        $scenario = $this->scenario([self::READY, ['send' => ['type' => 'cell', 'cell' => 1, 'bytes' => 100], 'payload' => 'abc'], ...$steps]);
        $deadline = hrtime(true) + 300_000_000;
        $started = hrtime(true);

        $this->executor($sessions, $files, $claim)->run(
            $claim,
            static fn (): bool => $stopAfterAWhile && hrtime(true) >= $deadline,
        );

        self::assertLessThan(self::WAIT_SECONDS, (hrtime(true) - $started) / 1e9);
        self::assertSame(DiscMenuStatus::Failed, $sessions->finished['status'] ?? null);
        self::assertSame($error, $sessions->finished['state']->error ?? null);
        self::assertSame([], $sessions->published, 'No part of the cut payload reached the session.');
        $log = DiscMenuRuntimeProcessTest::log($scenario);
        self::assertDirectoryDoesNotExist('/proc/' . $log[0]['pid']);
        self::assertSame([$claim->sessionId->toString(), $claim->sessionId->toString()], $files->removed, 'Removed when the claim starts and when it ends.');
    }

    /** @return iterable<string, array{list<array<string, mixed>>, bool, string}> */
    public static function incompletePayloadEndings(): iterable
    {
        yield 'runtime exits cleanly mid-payload' => [[['exit' => 0]], false, 'The disc menu stopped unexpectedly.'];
        yield 'runtime waits mid-payload until the job stops' => [[['await' => 1]], true, 'The disc menu was interrupted.'];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('mistypedFields')]
    public function testAMistypedFieldIsAProgrammingError(array $fields, callable $read): void
    {
        $this->expectException(LogicException::class);

        $read(new DiscMenuRuntimeMessage('overlay', $fields));
    }

    /** @return iterable<string, array{array<string, mixed>, callable(DiscMenuRuntimeMessage): mixed}> */
    public static function mistypedFields(): iterable
    {
        yield 'integer given as text' => [['button' => '1'], static fn (DiscMenuRuntimeMessage $message): int => $message->integer('button')];
        yield 'missing integer' => [[], static fn (DiscMenuRuntimeMessage $message): int => $message->integer('button')];
        yield 'text given as a number' => [['titleKey' => 1], static fn (DiscMenuRuntimeMessage $message): string => $message->text('titleKey')];
        yield 'optional text given as a list' => [['audioLanguage' => ['en']], static fn (DiscMenuRuntimeMessage $message): ?string => $message->optionalText('audioLanguage')];
        yield 'integer list given as a map' => [['cells' => ['first' => 1]], static fn (DiscMenuRuntimeMessage $message): array => $message->integers('cells')];
        yield 'integer list holding text' => [['cells' => [1, '2']], static fn (DiscMenuRuntimeMessage $message): array => $message->integers('cells')];
        yield 'buttons given as a map' => [['buttons' => ['one' => []]], static fn (DiscMenuRuntimeMessage $message): array => $message->buttons()];
        yield 'button that is not an object' => [['buttons' => [7]], static fn (DiscMenuRuntimeMessage $message): array => $message->buttons()];
        yield 'button edge given as text' => [
            ['buttons' => [['number' => 1, 'x1' => '0', 'y1' => 0, 'x2' => 1, 'y2' => 1]]],
            static fn (DiscMenuRuntimeMessage $message): array => $message->buttons(),
        ];
    }

    /** The message length that makes an error header exactly as long as the header limit. */
    private static function errorPadding(): int
    {
        return DiscMenuRuntimeProcess::HEADER_BYTES - strlen(json_encode(['type' => 'error', 'message' => ''], JSON_THROW_ON_ERROR));
    }

    /** @return array{number: int, x1: int, y1: int, x2: int, y2: int} */
    private static function button(int $number): array
    {
        return ['number' => min($number, 63), 'x1' => 10, 'y1' => 20, 'x2' => 110, 'y2' => 60];
    }

    /**
     * @param list<array<string, int>> $buttons
     *
     * @return array<string, mixed>
     */
    private static function overlay(array $buttons): array
    {
        return [
            'send' => ['type' => 'overlay', 'presentation' => 1, 'button' => 1, 'buttons' => $buttons, 'width' => 720, 'height' => 480],
            'payload64' => base64_encode(DiscMenuRuntimeProcessTest::PNG),
        ];
    }

    /**
     * @param list<int> $cells
     *
     * @return array<string, mixed>
     */
    private static function presentation(array $cells): array
    {
        return ['send' => ['type' => 'presentation', 'sequence' => 1, 'mode' => 'loop', 'domain' => 'menu', 'width' => 720, 'height' => 480, 'aspect' => '4:3', 'cells' => $cells]];
    }

    /** @param list<array<string, mixed>> $steps */
    private function scenario(array $steps): string
    {
        return DiscMenuRuntimeProcessTest::scenario($this->directory . '/library/Film', $steps);
    }

    /**
     * The fake runtime on the steps, started as the executor starts it: the library root and the
     * backup's path beneath it.
     *
     * @param list<array<string, mixed>> $steps
     */
    private function runtime(array $steps): DiscMenuRuntimeProcess
    {
        $this->scenario($steps);

        return DiscMenuRuntimeProcess::start(
            DiscMenuRuntimeProcessTest::command(),
            $this->directory . '/library',
            'Film/' . DiscMenuRuntimeProcessTest::BACKUP,
        );
    }

    private function readUntilRefused(DiscMenuRuntimeProcess $runtime): void
    {
        $deadline = hrtime(true) + (int) (self::WAIT_SECONDS * 1e9);
        while (!$runtime->exited() && hrtime(true) < $deadline) {
            $runtime->read(0.02);
        }
    }

    /** @return list<DiscMenuRuntimeMessage> */
    private function readMessages(DiscMenuRuntimeProcess $runtime, int $count): array
    {
        $messages = [];
        $deadline = hrtime(true) + (int) (self::WAIT_SECONDS * 1e9);
        while (count($messages) < $count && !$runtime->exited() && hrtime(true) < $deadline) {
            array_push($messages, ...$runtime->read(0.02));
        }

        return $messages;
    }

    private function executor(InMemoryDiscMenuSessionStore $sessions, TemporaryDiscMenuFiles $files, DiscMenuSessionClaim $claim): DiscMenuExecutor
    {
        $libraryId = Uuid::generate();
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::restricted([$libraryId]));
        $titles = new InMemoryDiscTitleVideoLookup();
        $titles->add(new DiscTitleSource(
            Uuid::generate(),
            $libraryId,
            $this->directory . '/library',
            'Film/' . DiscMenuRuntimeProcessTest::BACKUP,
            DiscFormat::Dvd,
            'dvd:title:1',
            1,
            $claim->videoPublicId,
            [0.0],
        ));

        return new DiscMenuExecutor(
            $sessions,
            $files,
            $titles,
            $scopes,
            new MediaExecutionPolicy(new DeploymentProfile()),
            new RecordingPresentationEncoder(),
            new NullLogger(),
            DiscMenuRuntimeProcessTest::command(),
            '/dev/null',
        );
    }
}
