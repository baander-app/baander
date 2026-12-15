<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuOverlay;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuTitle;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Infrastructure\Storage\WorkerOwnedTree;
use Closure;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The loop of one claimed session: it turns runtime messages into files and published state,
 * forwards the owner's inputs and keeps the lease. Presentations encode one at a time, the list's
 * first and the menu's own ahead of the rest; while one encodes, the encoder's poll runs the rest
 * of the loop. Files of overlay revisions and presentation lists that neither the current nor
 * the previous published state names go once no player can still be fetching them. A Blu-ray
 * session also bounds the total size of its runtime scratch, every session bounds the bytes
 * of its directory, and a runtime above the thread ceiling ends the session at its next
 * renewal, as does an owner who has lost the disc's library. A started title keeps the runtime:
 * the session stays open in content until the player calls a menu or a pop-up, reports the
 * title's end, or closes it. While the title plays without a pop-up, the session gives its video
 * slot back and asks for one again before it forwards the next input; the media worker may end
 * a parked session to bound how many it keeps. A failure throws a
 * DiscMenuFailure for the executor to record; a lost claim ends the loop silently.
 */
#[Exclude]
final class DiscMenuSessionRun
{
    public const int LEASE_SECONDS = 15;
    public const int CLIENT_SILENCE_SECONDS = 60;
    /** What a Blu-ray runtime may keep in its scratch, checked on each lease renewal. */
    public const int SCRATCH_LIMIT_BYTES = 1_073_741_824;
    /**
     * What a session's directory may hold, checked on each lease renewal and at each cell the
     * runtime appends. Every entry counts as one block at least, so the figure bounds file
     * counts too.
     */
    public const int DIRECTORY_LIMIT_BYTES = 4_294_967_296;
    /** What a runtime may run in threads, checked on each lease renewal. */
    public const int THREAD_CEILING = 256;
    /**
     * Presentation messages one navigation may send, from an input or a timed still's end to the
     * menu that waits. Each one rewrites the published state and queues an encode, and native
     * disc code can chain program chains or BD-J events without end.
     */
    public const int PRESENTATIONS_PER_NAVIGATION = 64;
    /**
     * How long a file stays after it left the previous published state. A player that applied
     * an older state may still ask for its files: it hears of a newer state by push, or within
     * its 5 s backstop read, and treats a missing file as a failed menu.
     */
    public const int REPLACED_FILE_WINDOW_NANOSECONDS = 15_000_000_000;
    /**
     * How many replaced overlay revisions and presentation lists may wait out that window; the
     * oldest goes first beyond it. 256 revisions last 8.5 s at 30 inputs a second.
     */
    public const int REPLACED_FILE_CEILING = 256;

    private const int INPUT_POLL_NANOSECONDS = 50_000_000;
    /** While the player plays a title, the only inputs are a menu call and the title's end. */
    private const int CONTENT_INPUT_POLL_NANOSECONDS = 250_000_000;
    private const int RENEW_NANOSECONDS = 2_000_000_000;
    private const int STOP_CHECK_NANOSECONDS = 250_000_000;
    private const float IDLE_WAIT_SECONDS = 0.05;
    private const array ACTIVATIONS = ['key enter', 'activate', 'menu', 'ended', 'popup'];
    /** A menu call from playback: `menu <menu> <title> <seconds>`. */
    private const string POSITIONED_MENU = '/\Amenu [a-z]+ ([0-9]{1,5}) ([0-9]{1,6}\.[0-9]{1,9})\z/D';

    private DiscMenuStatus $status = DiscMenuStatus::Preparing;

    /** @var array<int, DiscMenuPresentation> by sequence, in arrival order */
    private array $presentations = [];

    /**
     * Presentation messages since the current list started or the last timed still ended; a
     * repeated sequence counts again.
     */
    private int $listPresentations = 0;

    /**
     * Whether the latest presentation is a still with a time. The Blu-ray runtime ends such a
     * still without a navigate message, so the next presentation starts the count again.
     */
    private bool $timedStillShown = false;

    /** @var list<list<int>> the sequences of each list the current one replaced, oldest first; a title or an empty start is a list without any */
    private array $replacedLists = [];

    /** @var list<array{files: list<string>, at: int}> files neither the current nor the previous state names, oldest first */
    private array $replacedFiles = [];

    /** @var array<int, array{cells: list<int>, transport: bool}> the cells of each presentation still to encode, by sequence */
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

    /** The session gave its video slot back while its title plays. */
    private bool $parked = false;

    /**
     * The bytes of the session directory at the renewal that last measured it, and the cell bytes
     * appended since. Their sum is what the directory holds between two measurements, from below:
     * a cell the runtime removed since then keeps the sum high, so a flood never slips under the
     * budget until the next measurement corrects the baseline.
     */
    private int $sessionDirectoryBytes = 0;

    private int $appendedCellBytes = 0;

    /**
     * The runtime answered the last forwarded input. Until it does, the input can still lead to
     * presentations to encode, so the session keeps its slot.
     */
    private bool $answered = true;

    /** The disc has BD-J titles, which the runtime runs in its Java runtime. */
    private bool $bdj = false;

    /** The runtime sent a presentation, an overlay or a title. */
    private bool $shown = false;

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
        private readonly LibraryReadScopeProviderInterface $scopes,
        private readonly DiscMenuPresentationEncoderInterface $encoder,
        private readonly Closure $event,
        private readonly Closure $stopRequested,
        private readonly DiscMenuSlotInterface $slot = new KeptDiscMenuSlot(),
        private readonly ?string $scratch = null,
        private readonly int $scratchLimitBytes = self::SCRATCH_LIMIT_BYTES,
        private readonly int $replacedFileWindowNanoseconds = self::REPLACED_FILE_WINDOW_NANOSECONDS,
        private readonly int $replacedFileCeiling = self::REPLACED_FILE_CEILING,
        private readonly int $directoryLimitBytes = self::DIRECTORY_LIMIT_BYTES,
        private readonly int $threadCeiling = self::THREAD_CEILING,
    ) {
        $this->awaitingPresentation = ['trigger' => 'open', 'at' => hrtime(true)];
    }

    public function execute(): void
    {
        while (!$this->ended) {
            // Parks only here, between encodes, so no native work of the session still runs.
            $this->parkWhilePlaying();
            $this->pump(self::IDLE_WAIT_SECONDS);
            if (!$this->ended) {
                $this->encodeNext();
            }
        }
    }

    /**
     * Whether the run is of a BD-J disc and relayed nothing to show. The runtime does not observe
     * Java exceptions, so a BD-J title that fails in Java sends no error message: the exception
     * is only in the runtime's error output.
     */
    public function showedNothingOnBdj(): bool
    {
        return $this->bdj && !$this->shown;
    }

    /** A title plays without a pop-up and nothing is left to encode: the slot goes back. */
    private function parkWhilePlaying(): void
    {
        if ($this->parked || !$this->answered || $this->status !== DiscMenuStatus::Content
            || $this->overlay !== null || $this->pendingEncodes !== []
        ) {
            return;
        }
        $this->slot->release();
        $this->parked = true;
        ($this->event)(['event' => 'disc_menu_slot_released']);
    }

    /** Whether the session holds its slot again; until then its inputs wait. */
    private function unparked(): bool
    {
        if (!$this->parked) {
            return true;
        }
        $this->slot->request();
        if (!$this->slot->held()) {
            return false;
        }
        $this->parked = false;
        ($this->event)(['event' => 'disc_menu_slot_reacquired']);

        return true;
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
            if ($this->parked) {
                // Hears the media worker end the session even while no input asks for a slot.
                $this->slot->held();
            }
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
            $this->requireLibraryAccess();
            $this->boundScratch();
            $this->boundSessionDirectory();
            $this->boundThreads();
            $this->nextRenew = $now + self::RENEW_NANOSECONDS;
        }
        if ($now >= $this->nextStopCheck) {
            if (($this->stopRequested)()) {
                throw new DiscMenuFailure('The disc menu was interrupted.', 'The media job was asked to stop.');
            }
            $this->nextStopCheck = $now + self::STOP_CHECK_NANOSECONDS;
        }
    }

    /**
     * The owner can lose the disc's library, or the account, while the menu runs; the claim
     * checked both once. The renewal reads only the owner's library scope and tests the library
     * the claim resolved, because resolving the backup again walks its tree.
     */
    private function requireLibraryAccess(): void
    {
        if (!$this->scopes->forUser($this->claim->ownerId)->allows($this->source->libraryId)) {
            throw new DiscMenuFailure('This disc is not available.', 'The owner can no longer read the disc\'s library.');
        }
    }

    /** The runtime caps each scratch file; the session caps their sum, give or take one tick of writes. */
    private function boundScratch(): void
    {
        if ($this->scratch === null) {
            return;
        }
        $bytes = WorkerOwnedTree::bytes($this->scratch, $this->scratchLimitBytes);
        if ($bytes > $this->scratchLimitBytes) {
            throw new DiscMenuFailure(
                'The disc menu stopped: the disc stored more data than a menu may keep.',
                sprintf('The runtime scratch passed %d bytes.', $this->scratchLimitBytes),
            );
        }
    }

    /**
     * The session's directory shares the worker's storage with transcodes, so each renewal
     * measures it and each appended cell is checked against the last measurement. The walk
     * stops once past the budget, so a renewal cannot outlast its lease.
     */
    private function boundSessionDirectory(): void
    {
        $this->sessionDirectoryBytes = WorkerOwnedTree::bytes(
            $this->files->directory($this->claim->sessionId),
            $this->directoryLimitBytes,
        );
        $this->appendedCellBytes = 0;
        if ($this->sessionDirectoryBytes > $this->directoryLimitBytes) {
            throw $this->directoryOverBudget();
        }
    }

    private function directoryOverBudget(): DiscMenuFailure
    {
        return new DiscMenuFailure(
            'The disc menu stopped: the disc wrote more data than a menu may keep.',
            sprintf('The session directory passed %d bytes.', $this->directoryLimitBytes),
        );
    }

    /**
     * No kernel limit counts one process's threads, so the renewal reads the runtime's own
     * count from /proc and ends the session above the ceiling. A status that cannot be read
     * is not a violation, and neither is one whose first thread is a zombie or dead: the
     * runtime is gone, and its closed output reports that on the next read.
     */
    private function boundThreads(): void
    {
        $status = $this->runtime->status();
        if ($status === null) {
            return;
        }
        ['threads' => $threads, 'state' => $state] = $status;
        if ($threads <= $this->threadCeiling || in_array($state[0], ['Z', 'X'], true)) {
            return;
        }
        throw new DiscMenuFailure(
            'The disc menu stopped: the disc started more threads than a menu may use.',
            sprintf('The runtime reached %d threads.', $threads),
        );
    }

    private function handle(DiscMenuRuntimeMessage $message): void
    {
        // A title, a refusal or a closed pop-up settles the title playback the session can park in.
        if (in_array($message->type, ['title', 'ignored', 'overlay'], true)) {
            $this->answered = true;
        }
        if (in_array($message->type, ['presentation', 'overlay', 'title'], true)) {
            $this->shown = true;
        }
        switch ($message->type) {
            case 'ready':
                $this->bdj = ($message->fields['bdj'] ?? null) === true;
                break;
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
                $this->acknowledgeInputs($message->text('command'));
                break;
            case 'error':
                throw new DiscMenuFailure(
                    DiscMenuRuntimeProcess::failureMessage($message->text('message')),
                    'The runtime reported: ' . $message->text('message'),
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
        $this->appendedCellBytes += strlen($message->payload);
        if ($this->sessionDirectoryBytes + $this->appendedCellBytes > $this->directoryLimitBytes) {
            throw $this->directoryOverBudget();
        }
    }

    private function addPresentation(DiscMenuRuntimeMessage $message): void
    {
        $newList = $this->restartPresentations || $this->presentations === [];
        if ($this->restartPresentations) {
            $this->dropPendingEncodes();
            // The overlay's buttons belong to a presentation that is gone.
            $this->overlay = null;
            $this->restartPresentations = false;
        }
        if ($newList) {
            $this->replacePresentations();
        }
        if ($this->timedStillShown) {
            $this->listPresentations = 0;
        }
        if (++$this->listPresentations > self::PRESENTATIONS_PER_NAVIGATION) {
            throw new DiscMenuFailure(
                'The disc menu stopped: the disc showed more videos in one step than a menu may.',
                sprintf('A navigation passed %d presentations.', self::PRESENTATIONS_PER_NAVIGATION),
            );
        }
        $sequence = $message->integer('sequence');
        $aspect = $message->text('aspect') === '16:9' ? '16:9' : '4:3';
        $mode = match ($message->text('mode')) {
            'loop' => 'loop',
            'still' => 'still',
            default => 'once',
        };
        $presentation = new DiscMenuPresentation(
            $sequence,
            $mode,
            $aspect,
            $message->integer('width'),
            $message->integer('height'),
            false,
            $mode === 'still' ? $message->optionalNumber('stillSeconds') : null,
        );
        $this->presentations[$sequence] = $presentation;
        $this->timedStillShown = $presentation->stillSeconds !== null;
        $this->pendingEncodes[$sequence] = [
            'cells' => $message->integers('cells'),
            'transport' => $message->optionalText('container') === 'mpegts',
        ];
        // The disc left the title for a menu, by a menu call or by the title's post commands.
        if ($this->status === DiscMenuStatus::Content) {
            $this->status = DiscMenuStatus::Menu;
            $this->title = null;
        }
        if ($this->publish() && $newList) {
            $this->retireReplacedLists();
        }
    }

    private function navigate(DiscMenuRuntimeMessage $message): void
    {
        $this->restartPresentations = true;
        $this->awaitingPresentation = ['trigger' => $message->text('reason'), 'at' => $this->lastActivationAt ?? hrtime(true)];
        $this->lastActivationAt = null;
    }

    /**
     * Shows an overlay. A pop-up overlay opens over the playing title, which keeps playing; its
     * closing overlay removes it. Any other overlay is a menu, which replaces the title.
     */
    private function showOverlay(DiscMenuRuntimeMessage $message): void
    {
        $popup = $message->optionalBoolean('popup');
        if ($popup === false) {
            $this->overlay = null;
            $this->awaitingOverlay = null;
            $this->publish();

            return;
        }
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
            $message->integer('width'),
            $message->integer('height'),
            $popup === true,
        );
        if ($popup !== true || $this->status !== DiscMenuStatus::Content) {
            $this->status = DiscMenuStatus::Menu;
            $this->title = null;
        }
        if ($this->publish() && $revision > 2) {
            $this->replaced([
                $this->files->overlayPath($this->claim->sessionId, $revision - 2),
                $this->files->actionOverlayPath($this->claim->sessionId, $revision - 2),
            ]);
        }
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
            $message->optionalNumber('seconds') ?? ($target->chapterStarts[$chapter - 1] ?? 0.0),
            $message->optionalText('audioLanguage'),
            $message->optionalText('subtitleLanguage'),
            $message->optionalInteger('title') ?? (int) substr($key, strrpos($key, ':') + 1),
            ++$this->titleSequence,
            self::stream($message->optionalInteger('audio')),
            self::stream($message->optionalInteger('subtitle')),
        );
        $this->dropPendingEncodes();
        $this->replacePresentations();
        $this->overlay = null;
        $this->restartPresentations = false;
        $this->awaitingOverlay = null;
        $this->status = DiscMenuStatus::Content;
        if ($this->publish()) {
            $this->retireReplacedLists();
        }
    }

    /** The current list becomes the previous one; the session starts a new list. */
    private function replacePresentations(): void
    {
        $this->replacedLists[] = array_keys($this->presentations);
        $this->presentations = [];
        $this->listPresentations = 0;
    }

    /**
     * After the publish that starts a list, the lists before the previous one are named by no
     * state the player can hold, so their files are replaced. A runtime that numbers a
     * presentation again keeps the file the current or the previous list names.
     */
    private function retireReplacedLists(): void
    {
        $previous = $this->replacedLists[array_key_last($this->replacedLists)] ?? [];
        while (count($this->replacedLists) > 1) {
            $files = [];
            foreach (array_shift($this->replacedLists) as $sequence) {
                if (!isset($this->presentations[$sequence]) && !in_array($sequence, $previous, true)) {
                    $files[] = $this->files->presentationPath($this->claim->sessionId, $sequence);
                }
            }
            $this->replaced($files);
        }
    }

    /**
     * Queues files no published state the player may still hold names, and deletes those that
     * left the previous state longer ago than the window, or the oldest beyond the ceiling.
     * Runs only after an accepted publish; a hard link into the encode cache leaves the cache
     * entry.
     *
     * @param list<string> $files
     */
    private function replaced(array $files): void
    {
        $now = hrtime(true);
        $this->replacedFiles[] = ['files' => $files, 'at' => $now];
        while ($this->replacedFiles !== [] && (
            count($this->replacedFiles) > $this->replacedFileCeiling
            || $now - $this->replacedFiles[0]['at'] >= $this->replacedFileWindowNanoseconds
        )) {
            foreach (array_shift($this->replacedFiles)['files'] as $file) {
                @unlink($file);
            }
        }
    }

    private function dropPendingEncodes(): void
    {
        foreach ($this->pendingEncodes as $pending) {
            $this->removeCells($pending['cells']);
        }
        $this->pendingEncodes = [];
    }

    /** A logical stream number, or null for the runtime's -1: no stream active. */
    private static function stream(?int $number): ?int
    {
        return $number === null || $number < 0 ? null : $number;
    }

    /**
     * An ignored command changes nothing on screen; publishing still acknowledges the inputs
     * forwarded so far. A refused menu call from the playing title starts the title again at the
     * position the call named, so the player goes on from where the viewer left it.
     */
    private function acknowledgeInputs(string $command): void
    {
        $this->awaitingOverlay = null;
        $title = $this->title;
        if ($this->status === DiscMenuStatus::Content && $title !== null
            && preg_match(self::POSITIONED_MENU, $command, $call) === 1 && (int) $call[1] === $title->number
        ) {
            $this->title = new DiscMenuTitle(
                $title->videoPublicId,
                $title->chapter,
                (float) $call[2],
                $title->audioLanguage,
                $title->subtitleLanguage,
                $title->number,
                ++$this->titleSequence,
                $title->audioStream,
                $title->subtitleStream,
            );
            $this->publish();

            return;
        }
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
            // The input waits for a video slot; the next poll offers it again.
            if (!$this->unparked()) {
                return;
            }
            $this->forwardedSequence = $input->sequence;
            $this->answered = false;
            if (!DiscMenuRuntimeProcess::accepts($input->command)) {
                $this->answered = true;
                ($this->event)(['event' => 'disc_menu_input_refused', 'inputSequence' => $input->sequence]);
                continue;
            }
            $this->runtime->send($input->command);
            $now = hrtime(true);
            $this->awaitingOverlay = ['sequence' => $input->sequence, 'at' => $now];
            if (array_any(self::ACTIVATIONS, static fn (string $prefix): bool => str_starts_with($input->command, $prefix))) {
                $this->lastActivationAt = $now;
            }
        }
    }

    /**
     * The list's first presentation, which the player shows first; then the menu the player can
     * skip to: the presentation the buttons belong to, or the loop or still that ends the list,
     * where the runtime waits for input; then arrival order.
     */
    private function nextEncode(): ?int
    {
        $first = array_key_first($this->presentations);
        $last = array_key_last($this->presentations);
        $waiting = $last !== null && $this->presentations[$last]->mode !== 'once' ? $last : null;
        foreach ([$first, $this->overlay?->presentation, $waiting] as $sequence) {
            if ($sequence !== null && isset($this->pendingEncodes[$sequence])) {
                return $sequence;
            }
        }

        return array_key_first($this->pendingEncodes);
    }

    private function encodeNext(): void
    {
        $sequence = $this->nextEncode();
        // Encoding is native work, which runs only on a held slot.
        if ($sequence === null || !$this->unparked()) {
            return;
        }
        ['cells' => $cells, 'transport' => $transport] = $this->pendingEncodes[$sequence];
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
                $transport,
            );
        } finally {
            $this->removeCells($cells);
        }
        // A navigation during the encode can have replaced the presentation, which no state
        // then named as ready, so no player asks for its file.
        if (!$encoded || $this->ended || !isset($this->presentations[$sequence])) {
            if ($encoded && !$this->ended) {
                @unlink($this->files->presentationPath($this->claim->sessionId, $sequence));
            }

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

    /** Whether the store accepted the state; a refusal ends the loop. */
    private function publish(): bool
    {
        $published = $this->sessions->publish($this->claim, $this->status, $this->state(), $this->forwardedSequence);
        $this->publishedForwardedSequence = $this->forwardedSequence;
        if (!$published) {
            $this->ended = true;
        }

        return $published;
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
