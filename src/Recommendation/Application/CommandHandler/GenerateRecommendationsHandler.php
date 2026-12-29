<?php

declare(strict_types=1);

namespace App\Recommendation\Application\CommandHandler;

use App\Activity\Application\Port\ActivityPortInterface;
use App\Recommendation\Application\Command\DeleteGeneratedRecommendationsBySourceCommand;
use App\Recommendation\Application\Command\DeleteGeneratedRecommendationsOfSongsCommand;
use App\Recommendation\Application\Command\ExecuteRecommendationJobCommand;
use App\Recommendation\Application\Command\GenerateRecommendationsCommand;
use App\Recommendation\Application\Command\SaveRecommendationCommand;
use App\Recommendation\Application\DTO\RecommendationGenerationResult;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Recommendation\Application\Port\ComparedSongsInterface;
use App\Recommendation\Application\Port\RecommendationJobPortInterface;
use App\Recommendation\Application\Settings\RecommendationSettingDefinitions;
use App\Recommendation\Domain\Model\RecommendationJob;
use App\Recommendation\Domain\Service\CollaborativeFilteringCalculator;
use App\Recommendation\Domain\Service\GenreNeighbours;
use App\Recommendation\Domain\Sound\SoundMap;
use App\Recommendation\Domain\Sound\SoundMeasure;
use App\Recommendation\Domain\ValueObject\RecommendationJobStatus;
use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Shared\Application\Actor;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

final class GenerateRecommendationsHandler
{
    /** The scheduler records this as the run's last result. */
    public const string SKIPPED_AUTO_GENERATE_OFF = 'skipped: ' . RecommendationSettingDefinitions::AUTO_GENERATE . ' is off';

    private const STRATEGY_COLLABORATIVE = 'collaborative';
    private const STRATEGY_CONTENT = 'content';
    private const STRATEGY_GENRE = 'genre';

    /** The songs each strategy names for a song. */
    private const int SONGS_PER_STRATEGY = 15;
    private const int SONGS_OF_ONE_ALBUM = 3;

    /** After how many songs a strategy records its progress and looks whether the job was cancelled. */
    private const int SONGS_PER_REPORT = 250;

    /** How many missing songs one statement forgets. */
    private const int SONGS_PER_DELETION = 100;

    /** The share of all songs from which on an incremental run is a full one. */
    private const float MANY_SONGS = 0.1;

    /** How far before the last run an incremental run looks, for changes that were committed while that run read the songs. */
    private const string OVERLAP = '-10 minutes';

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly ComparedSongsInterface $songs,
        private readonly ActivityPortInterface $activityPort,
        private readonly CollaborativeFilteringCalculator $collaborativeCalculator,
        private readonly RecommendationJobPortInterface $jobPort,
        private readonly SystemSettingsPortInterface $settings,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return RecommendationGenerationResult|string the string is the skip of an automatic run
     *
     * @throws InvalidInputException for an unknown mode
     * @throws NotFoundException     for an unknown job ID
     * @throws ConflictException     when the given job is no longer pending
     */
    #[AsMessageHandler]
    public function __invoke(GenerateRecommendationsCommand $command): RecommendationGenerationResult|string
    {
        if (!$command->isFull() && !$command->isIncremental()) {
            throw new InvalidInputException(
                sprintf('Unknown recommendation generation mode "%s". Use "full" or "incremental".', $command->getMode()),
                ['mode' => $command->getMode()],
            );
        }

        // Read when the run fires, so an admin's change applies to the next run.
        if ($command->isAutomatic() && $this->settings->get(RecommendationSettingDefinitions::AUTO_GENERATE) !== true) {
            $this->logger->info('Scheduled recommendation generation skipped: ' . RecommendationSettingDefinitions::AUTO_GENERATE . ' is off.');

            return self::SKIPPED_AUTO_GENERATE_OFF;
        }

        $job = $this->job($command);
        if ($command->startsMeasuring) {
            $this->startMeasuring($command->isAutomatic());
        }

        if ($command->foreground) {
            return $this->runHere($job);
        }

        try {
            $this->commandBus->dispatch(new ExecuteRecommendationJobCommand($job->getId()));
        } catch (Throwable $failure) {
            $this->recordFailure($job, $failure);
            throw $failure;
        }

        return $this->result($job, RecommendationGenerationResult::EXECUTION_ASYNC);
    }

    /** Executes a queued job with dependencies and credentials owned by this process. */
    public function execute(Uuid $jobId): RecommendationGenerationResult
    {
        $job = $this->jobPort->getById($jobId)
            ?? throw new NotFoundException('Recommendation job not found.', ['jobId' => $jobId->toString()]);

        return $this->runHere($job);
    }

    /** The run compares what is measured by now. The round asks for another run when it measured more. */
    private function startMeasuring(bool $automatic): void
    {
        try {
            $this->commandBus->dispatch(new MeasureSongSoundsMessage($automatic));
        } catch (Throwable $failure) {
            $this->logger->warning('Could not start measuring how new songs sound; the hourly job does.', ['exception' => $failure]);
        }
    }

    private function job(GenerateRecommendationsCommand $command): RecommendationJob
    {
        $jobId = $command->getJobId();
        if ($jobId === null) {
            return $this->jobPort->create(
                isFull: $command->isFull(),
                userId: $command->getUserId(),
                metadata: [
                    'mode' => $command->getMode(),
                    'triggered_by' => $command->getActor() ?? Actor::SYSTEM,
                    'triggered_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                ],
            );
        }

        $job = $this->jobPort->getById($jobId)
            ?? throw new NotFoundException('Recommendation job not found.', ['jobId' => $jobId->toString()]);
        if ($job->getStatus() !== RecommendationJobStatus::Pending) {
            throw new ConflictException(
                sprintf('Only a pending recommendation job can be run; this one is %s.', $job->getStatus()->value),
                ['status' => $job->getStatus()->value],
            );
        }

        return $job;
    }

    /**
     * Runs the job in this process. The record moves to in progress, names each strategy as
     * it starts, and ends completed, failed with the error, or cancelled when an admin
     * cancelled it meanwhile. Each of these saves applies only while the stored
     * status is the one the run expects, as on the pool worker's path, so a cancellation
     * stored at any moment is kept.
     */
    private function runHere(RecommendationJob $job): RecommendationGenerationResult
    {
        // Spares reading the songs for a job cancelled before it started.
        if ($this->jobPort->storedStatus($job->getId()) !== RecommendationJobStatus::Pending) {
            return $this->stopped($job);
        }

        try {
            // The next incremental run looks from this start on, so it comes before any read.
            $job->markInProgress(0);
            if (!$this->jobPort->saveIfStatusIn($job, RecommendationJobStatus::Pending)) {
                return $this->stopped($job);
            }
            $missing = $this->songs->missing();
            $sounds = $this->sounds();
            $genres = $this->genres();
            $songs = $this->songsToRelate($job, $sounds, $genres, $missing);
            $job->setTotalSongs(count($songs));

            [$counts, $stopped] = $this->generate($job, $songs, $sounds, $genres);
            if (!$stopped) {
                // Not before: a run that stops leaves them for the next one, which finds others for the songs that suggest them.
                $this->forget($missing);
                $job->markCompleted($counts);
                $stopped = !$this->jobPort->saveIfStatusIn($job, RecommendationJobStatus::InProgress);
            }
            if ($stopped) {
                return $this->stopped($job, $counts);
            }
        } catch (Throwable $failure) {
            $this->recordFailure($job, $failure);

            throw $failure;
        }

        return $this->result($job, RecommendationGenerationResult::EXECUTION_SYNC, counts: $counts);
    }

    /**
     * Deletes the generator's rows from and to songs that no longer exist. Nothing deletes them with
     * the song, and they would take places among the suggestions.
     *
     * @param list<string> $missing
     */
    private function forget(array $missing): void
    {
        foreach (array_chunk($missing, self::SONGS_PER_DELETION) as $songs) {
            $this->commandBus->dispatch(new DeleteGeneratedRecommendationsOfSongsCommand($songs));
        }
    }

    /**
     * The songs whose relations the run finds anew: every song in a full run, or when no run has
     * completed yet. Otherwise the songs that changed or were played since the last completed run
     * began or that lack relations, the songs that the changed ones are related to now, and those that
     * suggest them. When many songs changed, they are related to most others, and the run takes all.
     *
     * @param list<string> $missing songs that no longer exist and that the generator's rows name
     *
     * @return list<string>
     */
    private function songsToRelate(RecommendationJob $job, SoundMap $sounds, GenreNeighbours $genres, array $missing): array
    {
        $since = $job->isFull() ? null : $this->jobPort->lastCompletedRunStartedAt()?->modify(self::OVERLAP);
        if ($since === null) {
            return $this->songs->all();
        }

        $all = $this->songs->all();
        $changed = $this->songs->changedSince($since);
        if (count($changed) > count($all) * self::MANY_SONGS) {
            return $all;
        }
        array_push($changed, ...$this->songs->unrelated(SoundMeasure::VERSION));
        $songs = array_fill_keys([...$changed, ...$this->songs->playedSince($since), ...$this->songs->suggesting($changed), ...array_diff($this->songs->suggesting($missing), $missing)], true);
        foreach ($changed as $song) {
            $songs += $sounds->near($song, self::SONGS_PER_STRATEGY, self::SONGS_OF_ONE_ALBUM) + $genres->of($song);
        }

        return array_keys($songs);
    }

    /**
     * Replaces the generator's recommendations of the given songs, one strategy after another and song
     * by song, so a run that stops leaves every song with its old rows or its new ones. Each strategy
     * looks for relations among all songs. Member rows stay; a row whose key a member's row or an
     * overlapping run holds is skipped and not counted.
     *
     * @param list<string> $songs
     *
     * @return array{0: array<string, int>, 1: bool} the counts per strategy, and whether the run stopped because its job moved on, such as an admin cancelling it
     */
    private function generate(RecommendationJob $job, array $songs, SoundMap $sounds, GenreNeighbours $genres): array
    {
        $strategies = [
            self::STRATEGY_COLLABORATIVE => $this->playedByTheSamePeople(...),
            self::STRATEGY_CONTENT => static fn (): callable => static fn (string $song): array => $sounds->near($song, self::SONGS_PER_STRATEGY, self::SONGS_OF_ONE_ALBUM),
            self::STRATEGY_GENRE => static fn (): callable => static fn (string $song): array => $genres->of($song),
        ];
        $counts = array_fill_keys(array_keys($strategies), 0);

        foreach ($strategies as $strategy => $prepare) {
            if (!$this->report($job, $strategy, 0, $counts)) {
                return [$counts, true];
            }
            // Content and genre rows belong to no user; collaborative rows belong to the run's user, if it has one.
            $userId = $strategy === self::STRATEGY_COLLABORATIVE ? $job->getUserId() : null;
            $relatedTo = $prepare();
            foreach ($songs as $index => $song) {
                $counts[$strategy] += $this->replace($song, $strategy, $userId, $relatedTo($song));
                if (($index + 1) % self::SONGS_PER_REPORT === 0 && !$this->report($job, $strategy, $index + 1, $counts)) {
                    return [$counts, true];
                }
            }
        }

        return [$counts, false];
    }

    /**
     * @param array<string, float> $related the scores of the related songs
     *
     * @return int the rows stored
     */
    private function replace(string $song, string $strategy, ?Uuid $userId, array $related): int
    {
        $this->commandBus->dispatch(new DeleteGeneratedRecommendationsBySourceCommand(
            sourceType: (string) RecommendationType::song(),
            sourceId: $song,
            userId: $userId,
            sharedNames: $userId === null ? [$strategy] : [],
        ));
        $stored = 0;
        foreach ($related as $target => $score) {
            $saved = $this->commandBus->dispatch(new SaveRecommendationCommand(
                sourceType: RecommendationType::song(),
                sourceId: $song,
                targetType: RecommendationType::song(),
                targetId: $target,
                score: $score,
                userId: $userId,
                name: $strategy,
            ));
            $stored += (int) ($saved->last(HandledStamp::class)?->getResult() === true);
        }

        return $stored;
    }

    /**
     * Records how far the run is.
     *
     * @param array<string, int> $counts
     *
     * @return bool false when the job moved on meanwhile
     */
    private function report(RecommendationJob $job, string $strategy, int $songs, array $counts): bool
    {
        $job->updateProgress($strategy, $songs, $counts);

        return $this->jobPort->saveIfStatusIn($job, RecommendationJobStatus::InProgress);
    }

    /** @return callable(string): array<string, float> the songs related to a song, with their scores */
    private function playedByTheSamePeople(): callable
    {
        $histories = $this->activityPort->getAllListeningHistories();

        return fn (string $song): array => array_filter(
            array_column($this->collaborativeCalculator->coOccurrence($song, $histories, self::SONGS_PER_STRATEGY), 'score', 'id'),
            static fn (float|int $score): bool => $score >= 0.01,
        );
    }

    private function sounds(): SoundMap
    {
        $sounds = new SoundMap();
        foreach ($this->songs->sounds(SoundMeasure::VERSION) as $song => ['album' => $album, 'sound' => $sound]) {
            $sounds->add($song, $album, $sound);
        }

        return $sounds;
    }

    private function genres(): GenreNeighbours
    {
        $genres = new GenreNeighbours(self::SONGS_PER_STRATEGY);
        foreach ($this->songs->genres() as $song => $names) {
            $genres->add($song, $names);
        }

        return $genres;
    }

    /** Marks the job failed without hiding the run's own error if recording it fails too. */
    private function recordFailure(RecommendationJob $job, Throwable $failure): void
    {
        try {
            $job->markFailed($failure->getMessage());
            // A job cancelled meanwhile stays cancelled.
            $this->jobPort->saveIfStatusIn($job, RecommendationJobStatus::Pending, RecommendationJobStatus::InProgress);
        } catch (Throwable $recordFailure) {
            $this->logger->error('Could not mark the recommendation job failed.', [
                'job_id' => $job->getId()->toString(),
                'error' => $failure->getMessage(),
                'record_error' => $recordFailure->getMessage(),
            ]);
        }
    }

    /**
     * The result of a run that stopped because another process moved its job on. It reports
     * the stored status: cancelled by an admin, or failed by the cleanup at server start. A
     * job whose record is gone counts as cancelled.
     *
     * @param array<string, int> $counts
     */
    private function stopped(RecommendationJob $job, array $counts = []): RecommendationGenerationResult
    {
        $status = $this->jobPort->storedStatus($job->getId()) ?? RecommendationJobStatus::Cancelled;

        return $this->result($job, RecommendationGenerationResult::EXECUTION_SYNC, $status, $counts);
    }

    /** @param array<string, int> $counts */
    private function result(
        RecommendationJob $job,
        string $execution,
        ?RecommendationJobStatus $status = null,
        array $counts = [],
    ): RecommendationGenerationResult {
        return new RecommendationGenerationResult(
            jobId: $job->getId()->toString(),
            publicId: $job->getPublicId()->toString(),
            mode: $job->isFull() ? GenerateRecommendationsCommand::MODE_FULL : GenerateRecommendationsCommand::MODE_INCREMENTAL,
            status: ($status ?? $job->getStatus())->value,
            execution: $execution,
            counts: $counts,
        );
    }
}
