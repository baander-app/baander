<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use Closure;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The loop of one claimed session: it turns runtime messages into files and published state,
 * forwards the owner's inputs and keeps the lease. Presentations encode one at a time in
 * arrival order; while one encodes, the encoder's poll runs the rest of the loop. A started
 * title keeps the runtime: the session stays open in content until the player calls a menu,
 * reports the title's end, or closes it. A failure throws a DiscMenuFailure for the executor
 * to record; a lost claim ends the loop silently.
 */
#[Exclude]
final class DiscMenuSessionRun
{
    public const int LEASE_SECONDS = 15;
    public const int CLIENT_SILENCE_SECONDS = 60;

    private const int INPUT_POLL_NANOSECONDS = 50_000_000;
    /** While the player plays a title, the only inputs are a menu call and the title's end. */
    private const int CONTENT_INPUT_POLL_NANOSECONDS = 250_000_000;
    private const int RENEW_NANOSECONDS = 2_000_000_000;
    private const int STOP_CHECK_NANOSECONDS = 250_000_000;
    private const float IDLE_WAIT_SECONDS = 0.05;
    private const array ACTIVATIONS = ['key enter', 'activate', 'menu', 'ended'];
    /** A menu call from playback: `menu <menu> <title> <seconds>`. */
    private const string POSITIONED_MENU = '/\Amenu [a-z]+ [0-9]+ [0-9.]+\z/D';

    private DiscMenuStatus $status = DiscMenuStatus::Preparing;

    /** @var array<int, DiscMenuPresentation> by sequence, in arrival order */
    private array $presentations = [];

    /** @var array<int, list<int>> the cells of each presentation still to encode, by sequence */
    private array $pendingEncodes = [];

    /** The next presentation starts a new list: an activation or menu call moved the navigation. */
    private bool $restartPresentations = false;

    private ?DiscMenuOverlay $overlay = null;

    /** The title the player plays while the session is in content. */
    private ?DiscMenuTitle $title = null;
    private int $overlayRevision = 0;
    private int $forwardedSequence = 0;
    private int $publishedForwardedSequence = 0;
    private bool $ended = false;
    private int $nextInputPoll = 0;
    private int $nextRenew = 0;
    private int $nextStopCheck = 0;

    /** @var array{sequence: int, at: int}|null the newest forwarded command still waiting for an overlay */
    private ?array $awaitingOverlay = null;

    /** @var array{trigger: string, at: int}|null the navigation still waiting for a ready presentation */
    private ?array $awaitingPresentation;

    private ?int $lastActivationAt = null;

    /** Titles started so far; the player tells a new start of the same title by it. */
    private int $titleSequence = 0;

    /**
     * A menu call from playback placed the navigation at the viewer's position, so the next title
     * starts where the runtime reports, which is that position after an authored resume. Without
     * it a title starts at its chapter's start from the chapter table, which is frame exact.
     */
    private bool $resumable = false;

    /**
     * @param Closure(array<string, mixed>): void $event
     * @param Closure(): bool                     $stopRequested
     */
    public function __construct(
        private readonly DiscMenuSessionClaim $claim,
        private readonly DiscTitleSource $source,
        private readonly DiscMenuRuntimeProcess $runtime,
        private readonly DiscMenuSessionStoreInterface $sessions,
        private readonly DiscMenuFilesInterface $files,
        private readonly DiscTitleVideoLookupInterface $titles,
        private readonly DiscMenuPresentationEncoderInterface $encoder,
        private readonly Closure $event,
        private readonly Closure $stopRequested,
    ) {
        $this->awaitingPresentation = ['trigger' => 'open', 'at' => hrtime(true)];
    }

    public function execute(): void
    {
        while (!$this->ended) {
            $this->pump(self::IDLE_WAIT_SECONDS);
            if (!$this->ended) {
                $this->encodeNext();
            }
        }
    }

    private function pump(float $waitSeconds): void
    {
        foreach ($this->runtime->read($waitSeconds) as $message) {
            $this->handle($message);
            if ($this->ended) {
                return;
            }
        }
        if ($this->runtime->exited()) {
            throw new DiscMenuFailure('The disc menu stopped unexpectedly.', 'The runtime closed its output without ending the session.');
        }
        $now = hrtime(true);
        if ($now >= $this->nextInputPoll) {
            $this->forwardInputs();
            $this->nextInputPoll = $now + ($this->status === DiscMenuStatus::Content
                ? self::CONTENT_INPUT_POLL_NANOSECONDS
                : self::INPUT_POLL_NANOSECONDS);
        }
        if ($now >= $this->nextRenew) {
            if (!$this->sessions->renew($this->claim, self::LEASE_SECONDS, self::CLIENT_SILENCE_SECONDS)) {
                $this->ended = true;

                return;
            }
            $this->nextRenew = $now + self::RENEW_NANOSECONDS;
        }
        if ($now >= $this->nextStopCheck) {
            if (($this->stopRequested)()) {
                throw new DiscMenuFailure('The disc menu was interrupted.', 'The media job was asked to stop.');
            }
            $this->nextStopCheck = $now + self::STOP_CHECK_NANOSECONDS;
        }
    }

    private function handle(DiscMenuRuntimeMessage $message): void
    {
        switch ($message->type) {
            case 'cell':
                $this->appendCell($message);
                break;
            case 'presentation':
                $this->addPresentation($message);
                break;
            case 'navigate':
                $this->navigate($message);
                break;
            case 'overlay':
                $this->showOverlay($message);
                break;
            case 'title':
                $this->startTitle($message);
                break;
            case 'ignored':
                $this->acknowledgeInputs();
                break;
            case 'error':
                throw new DiscMenuFailure(
                    'The disc menu failed: ' . mb_substr($message->text('message'), 0, 200),
                    $this->runtime->errorTail(),
                );
            case 'stopped':
                $this->finish(DiscMenuStatus::Closed, $this->state());
                break;
        }
    }

    private function appendCell(DiscMenuRuntimeMessage $message): void
    {
        $path = $this->files->cellPath($this->claim->sessionId, $message->integer('cell'));
        if (file_put_contents($path, $message->payload, FILE_APPEND) === false) {
            throw new RuntimeException('A disc menu cell could not be written.');
        }
    }

    private function addPresentation(DiscMenuRuntimeMessage $message): void
    {
        if ($this->restartPresentations) {
            array_map($this->removeCells(...), $this->pendingEncodes);
            $this->pendingEncodes = [];
            $this->presentations = [];
            // The overlay's buttons belong to a presentation that is gone.
            $this->overlay = null;
            $this->restartPresentations = false;
        }
        $sequence = $message->integer('sequence');
        $aspect = $message->text('aspect') === '16:9' ? '16:9' : '4:3';
        $mode = match ($message->text('mode')) {
            'loop' => 'loop',
            'still' => 'still',
            default => 'once',
        };
        $this->presentations[$sequence] = new DiscMenuPresentation(
            $sequence,
            $mode,
            $aspect,
            $message->integer('width'),
            $message->integer('height'),
            false,
            $mode === 'still' ? $message->optionalNumber('stillSeconds') : null,
        );
        $this->pendingEncodes[$sequence] = $message->integers('cells');
        // The disc left the title for a menu, by a menu call or by the title's post commands.
        if ($this->status === DiscMenuStatus::Content) {
            $this->status = DiscMenuStatus::Menu;
            $this->title = null;
        }
        $this->publish();
    }

    private function navigate(DiscMenuRuntimeMessage $message): void
    {
        $this->restartPresentations = true;
        $this->awaitingPresentation = ['trigger' => $message->text('reason'), 'at' => $this->lastActivationAt ?? hrtime(true)];
        $this->lastActivationAt = null;
    }

    private function showOverlay(DiscMenuRuntimeMessage $message): void
    {
        $revision = ++$this->overlayRevision;
        self::writeImage($this->files->overlayPath($this->claim->sessionId, $revision), $message->payload);
        $action = $message->actionPayload !== '';
        if ($action) {
            self::writeImage($this->files->actionOverlayPath($this->claim->sessionId, $revision), $message->actionPayload);
        }
        $this->overlay = new DiscMenuOverlay(
            $revision,
            $message->integer('presentation'),
            $message->integer('button'),
            $message->buttons(),
            $action,
        );
        $this->status = DiscMenuStatus::Menu;
        $this->title = null;
        $this->publish();
        if ($this->awaitingOverlay !== null) {
            ($this->event)([
                'event' => 'disc_menu_overlay_published',
                'inputSequence' => $this->awaitingOverlay['sequence'],
                'milliseconds' => self::millisecondsSince($this->awaitingOverlay['at']),
            ]);
            $this->awaitingOverlay = null;
        }
    }

    /**
     * Hands the started title to the player and keeps the runtime for the way back. The menu's
     * presentations and overlay are gone with the navigation that left them.
     */
    private function startTitle(DiscMenuRuntimeMessage $message): void
    {
        $key = $message->text('titleKey');
        $target = $this->titles->videoForTitle($this->source->backupId, $key)
            ?? throw new DiscMenuFailure('The selected title is not available.', 'No bound Video plays ' . $key . '.');
        $chapter = $message->integer('chapter');
        $this->title = new DiscMenuTitle(
            $target->videoPublicId,
            $chapter,
            $this->startSeconds($target->chapterStarts, $chapter, $message->optionalNumber('seconds')),
            $message->optionalText('audioLanguage'),
            $message->optionalText('subtitleLanguage'),
            $message->optionalInteger('title') ?? (int) substr($key, strrpos($key, ':') + 1),
            ++$this->titleSequence,
            self::stream($message->optionalInteger('audio')),
            self::stream($message->optionalInteger('subtitle')),
        );
        $this->resumable = false;
        array_map($this->removeCells(...), $this->pendingEncodes);
        $this->pendingEncodes = [];
        $this->presentations = [];
        $this->overlay = null;
        $this->restartPresentations = false;
        $this->awaitingOverlay = null;
        $this->status = DiscMenuStatus::Content;
        $this->publish();
    }

    /**
     * Where the title starts: the runtime's title time after a menu call from playback, when that
     * time lies inside the reported chapter, as after an authored resume; otherwise the chapter's
     * start from the chapter table.
     *
     * @param list<float> $chapterStarts
     */
    private function startSeconds(array $chapterStarts, int $chapter, ?float $reported): float
    {
        $start = $chapterStarts[$chapter - 1] ?? 0.0;
        $end = $chapterStarts[$chapter] ?? INF;

        return $this->resumable && $reported !== null && $reported >= $start && $reported < $end ? $reported : $start;
    }

    /** A logical stream number, or null for the runtime's -1: no stream active. */
    private static function stream(?int $number): ?int
    {
        return $number === null || $number < 0 ? null : $number;
    }

    /** An ignored command changes nothing on screen; publishing still acknowledges the inputs forwarded so far. */
    private function acknowledgeInputs(): void
    {
        $this->awaitingOverlay = null;
        if ($this->forwardedSequence > $this->publishedForwardedSequence) {
            $this->publish();
        }
    }

    private function forwardInputs(): void
    {
        foreach ($this->sessions->inputsAfter($this->claim, $this->forwardedSequence) as $input) {
            if ($input->sequence <= $this->forwardedSequence) {
                continue;
            }
            $this->forwardedSequence = $input->sequence;
            if (!DiscMenuRuntimeProcess::accepts($input->command)) {
                ($this->event)(['event' => 'disc_menu_input_refused', 'inputSequence' => $input->sequence]);
                continue;
            }
            $this->runtime->send($input->command);
            $now = hrtime(true);
            $this->awaitingOverlay = ['sequence' => $input->sequence, 'at' => $now];
            if (array_any(self::ACTIVATIONS, static fn (string $prefix): bool => str_starts_with($input->command, $prefix))) {
                $this->lastActivationAt = $now;
            }
            if (preg_match(self::POSITIONED_MENU, $input->command) === 1) {
                $this->resumable = true;
            }
        }
    }

    private function encodeNext(): void
    {
        $sequence = array_key_first($this->pendingEncodes);
        if ($sequence === null) {
            return;
        }
        $cells = $this->pendingEncodes[$sequence];
        unset($this->pendingEncodes[$sequence]);
        $presentation = $this->presentations[$sequence] ?? null;
        if ($presentation === null) {
            $this->removeCells($cells);

            return;
        }
        // The runtime lists a cell it entered even when no pack arrived before the next one.
        $captured = array_map(fn (int $cell): string => $this->files->cellPath($this->claim->sessionId, $cell), $cells)
            |> (static fn (array $paths): array => array_filter($paths, is_file(...)))
            |> array_values(...);
        if ($captured === []) {
            throw new DiscMenuFailure('A disc menu video could not be prepared.', sprintf('Presentation %d has no captured cells.', $sequence));
        }
        try {
            $encoded = $this->encoder->encode(
                $presentation,
                $captured,
                $this->files->directory($this->claim->sessionId) . sprintf('/presentation-%d.ffconcat', $sequence),
                $this->files->presentationPath($this->claim->sessionId, $sequence),
                function () use ($sequence): bool {
                    $this->pump(0.0);

                    return !$this->ended && isset($this->presentations[$sequence]);
                },
            );
        } finally {
            $this->removeCells($cells);
        }
        // A navigation during the encode can have replaced the presentation.
        if (!$encoded || $this->ended || !isset($this->presentations[$sequence])) {
            return;
        }
        $this->presentations[$sequence] = $presentation->ready();
        $this->publish();
        if ($this->awaitingPresentation !== null) {
            ($this->event)([
                'event' => 'disc_menu_presentation_ready',
                'trigger' => $this->awaitingPresentation['trigger'],
                'milliseconds' => self::millisecondsSince($this->awaitingPresentation['at']),
            ]);
            $this->awaitingPresentation = null;
        }
    }

    /** @param list<int> $cells */
    private function removeCells(array $cells): void
    {
        foreach ($cells as $cell) {
            @unlink($this->files->cellPath($this->claim->sessionId, $cell));
        }
    }

    private function publish(): void
    {
        $published = $this->sessions->publish($this->claim, $this->status, $this->state(), $this->forwardedSequence);
        $this->publishedForwardedSequence = $this->forwardedSequence;
        if (!$published) {
            $this->ended = true;
        }
    }

    private static function writeImage(string $path, string $png): void
    {
        if (file_put_contents($path . '.part', $png) === false || !rename($path . '.part', $path)) {
            throw new RuntimeException('A disc menu overlay could not be written.');
        }
    }

    private function finish(DiscMenuStatus $status, DiscMenuState $state): void
    {
        $this->sessions->finish($this->claim, $status, $state);
        $this->ended = true;
    }

    private function state(): DiscMenuState
    {
        return new DiscMenuState(array_values($this->presentations), $this->overlay, $this->title);
    }

    private static function millisecondsSince(int $start): int
    {
        return intdiv(hrtime(true) - $start, 1_000_000);
    }
}
