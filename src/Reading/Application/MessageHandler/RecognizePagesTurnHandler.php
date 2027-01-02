<?php

declare(strict_types=1);

namespace App\Reading\Application\MessageHandler;

use App\Reading\Application\DTO\PageToRecognize;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Application\Port\PageRecognitionStoreInterface;
use App\Reading\Application\Service\LanguageRound;
use App\Reading\Application\Service\PageRecognition;
use App\Reading\Application\Settings\ReadingSettingDefinitions;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Service\WorkRounds;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * Runs a round of recognitions, a page in each turn. A page takes seconds, and the smallest deployments have a
 * single consumer, so whatever else waits on the async transport comes between two pages.
 */
final readonly class RecognizePagesTurnHandler
{
    /** Names the rounds; one runs at a time on the whole installation. */
    public const string WORK = 'reading.recognition';

    private const int NEXT_TURN_DELAY_MS = 100;

    /** One file may fail for a reason of its own; that many in a row mean that recognizing itself is broken. */
    private const int FAILURES_IN_A_ROW = 5;

    public function __construct(
        private PageRecognitionStoreInterface $store,
        private PageRecognition $recognition,
        private WorkRounds $rounds,
        private SystemSettingsPortInterface $settings,
        private JobCancellationCheckpointInterface $cancellation,
        private MessageBusInterface $bus,
        private LanguageRound $languages,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(RecognizePagesMessage $message): void
    {
        $round = $message->round ?? $this->rounds->start(self::WORK);
        if ($round === null || !$this->rounds->hold(self::WORK, $round)) {
            return;
        }
        try {
            $next = $this->turn($message, $round);
            if ($next !== null) {
                $this->bus->dispatch($next, [new DelayStamp(self::NEXT_TURN_DELAY_MS)]);

                return;
            }
        } catch (Throwable $failure) {
            // Otherwise the first turn's own retry would find this round running and leave the work to it.
            $this->rounds->end(self::WORK, $round);

            throw $failure;
        }
        $this->rounds->end(self::WORK, $round);
        // Without a copy the round has looked at no page before this turn.
        if ($message->copy !== null) {
            $this->languages->start();
        }
    }

    /**
     * @return RecognizePagesMessage|null null when the round is over
     *
     * @throws JobCancelledException
     */
    private function turn(RecognizePagesMessage $message, string $round): ?RecognizePagesMessage
    {
        $this->cancellation->check();
        if ($message->automatic && $this->settings->get(ReadingSettingDefinitions::RECOGNIZE_TEXT) !== true) {
            return null;
        }
        $page = $this->store->next($message->copy === null ? null : Uuid::fromString($message->copy));
        $failures = $page === null ? null : $this->recognize($page, $message->failures);
        // The next turn is a job of its own, so a cancellation of this one has to end the round here.
        $this->cancellation->check();

        return $page === null || $failures === null ? null : new RecognizePagesMessage($message->automatic, $round, $page->copyId->toString(), $failures);
    }

    /** @return int<0, max>|null the failures in a row by now; null when the round is over */
    private function recognize(PageToRecognize $page, int $failures): ?int
    {
        $of = ['page' => $page->page, 'path' => $page->path];
        try {
            $outcome = $this->recognition->recognize($page);
        } catch (Throwable $error) {
            $this->logger->warning('The words of page {page} of {path} could not be recognized; a round tries again in a day.', [...$of, 'exception' => $error]);

            return $this->afterFailure($failures);
        }

        return match ($outcome) {
            // Of a folder that is away, every file is, and the other libraries need not wait for it.
            null => $this->passOver($of, $failures),
            DocumentOutcome::ConfinementUnavailable => $this->giveUp('This server cannot confine the program that recognizes words, so it recognizes none.'),
            DocumentOutcome::LimitReached => $this->afterLimit($of, $failures),
            DocumentOutcome::Done, DocumentOutcome::Damaged, DocumentOutcome::Encrypted => 0,
        };
    }

    /**
     * @param array{page: int, path: string} $of
     * @param int<0, max>                    $failures
     *
     * @return int<0, max>
     */
    private function passOver(array $of, int $failures): int
    {
        $this->logger->notice('{path} is away or has changed since the last scan; a round looks for its words again in a day.', $of);

        return $failures;
    }

    /**
     * @param array{page: int, path: string} $of
     * @param int<0, max>                    $failures
     */
    private function afterLimit(array $of, int $failures): ?int
    {
        $this->logger->warning('Page {page} of {path} could not be read within the limits of time and memory; a round tries again in a day.', $of);

        return $this->afterFailure($failures);
    }

    /**
     * @param int<0, max> $failures
     *
     * @return int<1, max>|null
     */
    private function afterFailure(int $failures): ?int
    {
        return $failures + 1 < self::FAILURES_IN_A_ROW ? $failures + 1 : $this->giveUp('Recognizing pages keeps failing; the round ends here.');
    }

    private function giveUp(string $reason): null
    {
        $this->logger->error($reason);

        return null;
    }
}
