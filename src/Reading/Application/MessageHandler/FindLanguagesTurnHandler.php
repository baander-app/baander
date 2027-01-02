<?php

declare(strict_types=1);

namespace App\Reading\Application\MessageHandler;

use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\Port\PublicationLanguageStoreInterface;
use App\Reading\Domain\Service\TextLanguage;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Service\WorkRounds;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/** Runs a round that finds the languages of titles, a title in each turn, so that other work comes in between. */
final readonly class FindLanguagesTurnHandler
{
    /** Names the rounds; one runs at a time on the whole installation. */
    public const string WORK = 'reading.languages';

    private const int NEXT_TURN_DELAY_MS = 100;

    /** An import or a correction is writing the title, which is the next one again. */
    private const int HELD_TITLE_DELAY_MS = 5_000;

    /** More than most issues have, and read in a fraction of a second. */
    private const int PAGES = 60;

    public function __construct(
        private PublicationLanguageStoreInterface $languages,
        private TextLanguage $language,
        private WorkRounds $rounds,
        private JobCancellationCheckpointInterface $cancellation,
        private MessageBusInterface $bus,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(FindLanguagesMessage $message): void
    {
        $round = $message->round ?? $this->rounds->start(self::WORK);
        if ($round === null || !$this->rounds->hold(self::WORK, $round)) {
            return;
        }
        try {
            $delay = $this->turn();
            if ($delay !== null) {
                $this->bus->dispatch(new FindLanguagesMessage($round), [new DelayStamp($delay)]);

                return;
            }
        } catch (Throwable $failure) {
            // Otherwise the first turn's own retry would find this round running and leave the work to it.
            $this->rounds->end(self::WORK, $round);

            throw $failure;
        }
        $this->rounds->end(self::WORK, $round);
    }

    /**
     * @return int|null the wait for the next turn in milliseconds; null when no title waits
     *
     * @throws JobCancelledException
     */
    private function turn(): ?int
    {
        $this->cancellation->check();
        $title = $this->languages->next();
        if ($title === null) {
            return null;
        }
        $language = $this->language->of($this->languages->pages($title->id, self::PAGES));
        // The next turn is a job of its own, so a cancellation of this one has to end the round here.
        $this->cancellation->check();

        return $this->languages->keep($title, $language) ? self::NEXT_TURN_DELAY_MS : self::HELD_TITLE_DELAY_MS;
    }
}
