<?php

declare(strict_types=1);

namespace App\Recommendation\Application\MessageHandler;

use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Recommendation\Application\Port\SongSoundStoreInterface;
use App\Recommendation\Application\Service\SongSoundMeter;
use App\Recommendation\Application\Settings\RecommendationSettingDefinitions;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Shared\Application\Actor;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Service\WorkRounds;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * Runs a round of measurements in short turns, so other work on the async transport runs in between.
 * A round goes through the waiting songs once, in the order of their IDs. When it measured any, it
 * ends by asking for the recommendations of the songs it measured.
 */
final readonly class MeasureSongSoundsTurnHandler
{
    /** Names the rounds; one runs at a time. */
    public const string WORK = 'recommendation.sound_measuring';

    private const int TURN_SECONDS = 20;
    private const int SONGS_PER_PAGE = 20;

    /** The pause between two turns. */
    private const int NEXT_TURN_DELAY_MS = 100;

    /** One song may fail for a reason of its own; that many in a row mean that measuring itself is broken. */
    private const int FAILURES_IN_A_ROW = 5;

    public function __construct(
        private SongSoundStoreInterface $sounds,
        private SongSoundMeter $meter,
        private WorkRounds $rounds,
        private SystemSettingsPortInterface $settings,
        private JobCancellationCheckpointInterface $cancellation,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(MeasureSongSoundsMessage $message): void
    {
        $round = $message->round ?? $this->rounds->start(self::WORK);
        if ($round === null || !$this->rounds->hold(self::WORK, $round)) {
            return;
        }
        if ($message->automatic && $this->settings->get(RecommendationSettingDefinitions::AUTO_GENERATE) !== true) {
            $this->rounds->end(self::WORK, $round);

            return;
        }

        try {
            $next = $this->turn(new MeasureSongSoundsMessage($message->automatic, $round, $message->after, $message->measured, $message->failures));
        } catch (JobCancelledException $cancelled) {
            $this->rounds->end(self::WORK, $round);

            throw $cancelled;
        }
        if ($next->after !== null) {
            $this->bus->dispatch($next, [new DelayStamp(self::NEXT_TURN_DELAY_MS)]);

            return;
        }

        $this->rounds->end(self::WORK, $round);
        if ($next->measured > 0) {
            $this->bus->dispatch(new GenerateRecommendationsCommand(
                GenerateRecommendationsCommand::MODE_INCREMENTAL,
                automatic: $message->automatic,
                actor: Actor::SYSTEM,
                startsMeasuring: false,
            ));
        }
    }

    /** @return MeasureSongSoundsMessage where the round stands after the turn; without a place when it is over */
    private function turn(MeasureSongSoundsMessage $at): MeasureSongSoundsMessage
    {
        $ends = $this->clock->now()->modify('+' . self::TURN_SECONDS . ' seconds');
        [$after, $measured, $failures] = [$at->after, $at->measured, $at->failures];
        while (($songs = $this->sounds->waiting(SoundMeasure::VERSION, $after, self::SONGS_PER_PAGE)) !== []) {
            foreach ($songs as $song) {
                $this->cancellation->check();
                $after = $song->id;
                try {
                    $measured += (int) $this->meter->measure($song);
                    $failures = 0;
                } catch (Throwable $error) {
                    $this->sounds->putOff($song, SoundMeasure::VERSION);
                    $this->logger->warning('The sound of song {song_id} could not be measured; a round tries again in a day.', [
                        'song_id' => $song->id,
                        'exception' => $error,
                    ]);
                    if (++$failures === self::FAILURES_IN_A_ROW) {
                        $this->logger->error('Measuring songs keeps failing; the round ends here.');

                        break 2;
                    }
                }
                if ($this->clock->now() >= $ends) {
                    return new MeasureSongSoundsMessage($at->automatic, $at->round, $after, $measured, $failures);
                }
            }
        }

        return new MeasureSongSoundsMessage($at->automatic, $at->round, null, $measured);
    }
}
