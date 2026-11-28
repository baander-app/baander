<?php

declare(strict_types=1);

namespace App\Catalog\Application\MessageHandler;

use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Application\Intro\IntroPublicationBatch;
use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use App\Catalog\Application\Message\DrainIntroAnalysisMessage;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

final readonly class DrainIntroAnalysisHandler
{
    public function __construct(
        private IntroAnalysisRunStoreInterface $runs,
        private IntroDecisionStoreInterface $decisions,
        private IntroDetector $detector,
        private JobCancellationCheckpointInterface $cancellation,
        private MessageBusInterface $bus,
        private ?DrainOutroAnalysisHandler $outros = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(DrainIntroAnalysisMessage $message): void
    {
        $failures = [];
        $cancelled = false;
        try {
            $this->attempt('intro', $this->runTurn(...), $failures);
            if ($this->outros !== null) {
                $this->attempt('outro', $this->outros->runTurn(...), $failures);
            }
        } catch (JobCancelledException $error) {
            $cancelled = true;
            throw $error;
        } finally {
            if (!$cancelled) {
                $this->wakePending($failures);
            }
        }
        if ($failures !== []) {
            throw $failures[0];
        }
    }

    /** @param callable():mixed $work
     * @param list<Throwable> $failures
     */
    private function attempt(string $stage, callable $work, array &$failures): void
    {
        try {
            $work();
        } catch (JobCancelledException $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->logger->error('Episode analysis failed.', ['stage' => $stage, 'exception' => $error]);
            $failures[] = $error;
        }
    }

    /** @param list<Throwable> $failures */
    private function wakePending(array &$failures): void
    {
        $pending = false;
        $checks = ['intro_pending' => $this->runs->pending(...)];
        if ($this->outros !== null) {
            $checks['outro_pending'] = $this->outros->pending(...);
        }
        foreach ($checks as $stage => $check) {
            try {
                $pending = $check() || $pending;
            } catch (Throwable $error) {
                $pending = true;
                $this->logger->error('Episode analysis wake-up check failed.', ['stage' => $stage, 'exception' => $error]);
                $failures[] = $error;
            }
        }
        if ($pending) {
            $this->attempt('wake_up', fn () => $this->bus->dispatch(new DrainIntroAnalysisMessage(), [new DelayStamp(100)]), $failures);
        }
    }

    public function runTurn(?string $library = null, ?string $season = null): bool
    {
        $this->cancellation->check();
        $claim = $this->runs->claim($library, $season);
        if ($claim === null) {
            return false;
        }
        try {
            $sources = [];
            $hashes = [];
            $placements = $this->decisions->seasonPlacements(Uuid::fromString($claim['library']), Uuid::fromString($claim['season']));
            foreach ($placements as $placement) {
                if ($placement->durationMs === null || $placement->durationMs <= 0) {
                    continue;
                }
                $probe = $placement->probe;
                $streams = $probe['audioStreams'] ?? [];
                $selected = array_find($streams, static fn (array $stream): bool => ($stream['isDefault'] ?? false) === true) ?? ($streams[0] ?? []);
                $link = $placement->linkId->toString();
                $hashes[$link] = $placement->fileHash;
                $sources[] = [
                    'linkId' => $link, 'episodeId' => $placement->episodeId->toString(),
                    'fileId' => $placement->videoId->toString(), 'fileHash' => $placement->fileHash,
                    'path' => $placement->path, 'durationMs' => $placement->durationMs,
                    'audioStreamIndex' => $selected['streamIndex'] ?? null,
                    'sourceTimestampOrigin' => $probe['sourceTimestampOrigin'] ?? 0.0,
                    'chapters' => $probe['chapters'] ?? [],
                    'ownershipRequired' => count($placement->fileEpisodes) !== 1,
                    'ownershipRanges' => new EpisodeChapterOwnership()->resolve(
                        $probe['chapters'] ?? [],
                        $placement->fileEpisodes,
                        $placement->durationMs,
                    ),
                ];
            }
            $state = $claim['state'];
            if (isset($state['version']) && $state['version'] !== IntroDetector::VERSION) {
                throw new IntroAnalysisScratchMissing('The detector checkpoint version changed; analysis will restart.');
            }
            if (($state['hashes'] ?? $hashes) !== $hashes) {
                $state = [];
            }
            $deadline = microtime(true) + 40;
            $continue = function () use ($claim, $deadline): bool {
                $this->cancellation->check();
                return microtime(true) < $deadline && $this->runs->current($claim);
            };
            $result = ($state['publicationActive'] ?? false)
                ? ['state' => $state, 'complete' => true, 'results' => []]
                : $this->detector->advance($sources, $state, $continue, fn (array $window): array => $this->runs->loadWindow($claim, $window['key']));
            $result['state']['hashes'] = $hashes;
            foreach ($result['state']['publishedLinks'] ?? [] as $link => $_) {
                unset($result['results'][$link]);
            }
            if ($result['complete'] && ($result['state']['failures'] ?? []) !== []) {
                $retry = $this->detector->retryFailures($sources, $result['state']);
                $retry['hashes'] = $hashes;
                $retry['retryPending'] = true;
                foreach ($result['results'] as $link => $decision) {
                    if ($decision !== null) {
                        $retry['publishedLinks'][$link] = true;
                    }
                }
                $result['state']['afterPublication'] = $retry;
                $result['state']['failures'] = [];
                $result['results'] = array_filter($result['results'], static fn (?array $decision): bool => $decision !== null);
            } else {
                unset($result['state']['retryPending']);
            }
            if ($result['complete']) {
                $result = IntroPublicationBatch::next($result['state'], $result['results']);
            }
            $this->cancellation->check();
            if (!$this->runs->finish($claim, $result['state'], $result['complete'], $result['results'])) {
                $this->runs->release($claim);
            }
        } catch (IntroAnalysisCapacityExceeded $error) {
            $this->runs->release($claim, true);
            throw $error;
        } catch (IntroAnalysisScratchMissing $error) {
            $this->runs->release($claim, discardProgress: true);
            throw $error;
        } catch (JobCancelledException $error) {
            $this->runs->release($claim, true);
            throw $error;
        } catch (\Throwable $error) {
            $this->runs->release($claim);
            throw $error;
        }
        return true;
    }
}
