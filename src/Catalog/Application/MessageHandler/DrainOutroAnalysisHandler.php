<?php

declare(strict_types=1);

namespace App\Catalog\Application\MessageHandler;

use App\Catalog\Application\Intro\EpisodeChapterOwnership;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use App\Shared\Application\JobCancelledException;
use App\Catalog\Application\Outro\OutroDetector;
use App\Catalog\Application\Outro\OutroEvidence;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Application\Port\OutroAnalysisRunStoreInterface;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final readonly class DrainOutroAnalysisHandler
{
    public function __construct(
        private OutroAnalysisRunStoreInterface $runs,
        private IntroDecisionStoreInterface $placements,
        private OutroDetector $detector,
        private JobCancellationCheckpointInterface $cancellation,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function pending(): bool
    {
        return $this->runs->pending();
    }

    public function runTurn(): bool
    {
        $this->cancellation->check();
        $claim = $this->runs->claim();
        if ($claim === null) {
            return false;
        }
        try {
            $sources = [];
            $hashes = [];
            $evidence = [];
            foreach ($this->placements->seasonPlacements(Uuid::fromString($claim['library']), Uuid::fromString($claim['season'])) as $placement) {
                if ($placement->durationMs === null || $placement->durationMs <= 0) {
                    continue;
                }
                $streams = $placement->probe['audioStreams'] ?? [];
                $audio = array_find($streams, static fn (array $stream): bool => ($stream['isDefault'] ?? false) === true) ?? ($streams[0] ?? []);
                $key = $placement->linkId->toString();
                $hashes[$key] = $placement->fileHash;
                $evidence[$key] = OutroEvidence::hash($placement);
                $sources[] = ['linkId' => $key, 'episodeId' => $placement->episodeId->toString(),
                    'fileId' => $placement->videoId->toString(), 'fileHash' => $placement->fileHash,
                    'path' => $placement->path, 'durationMs' => $placement->durationMs,
                    'audioStreamIndex' => $audio['streamIndex'] ?? null,
                    'sourceTimestampOrigin' => $placement->probe['sourceTimestampOrigin'] ?? 0.0,
                    'chapters' => $placement->probe['chapters'] ?? [],
                    'ownershipRequired' => count($placement->fileEpisodes) !== 1,
                    'ownershipRanges' => new EpisodeChapterOwnership()->resolve($placement->probe['chapters'] ?? [], $placement->fileEpisodes, $placement->durationMs)];
            }
            $state = $claim['state'];
            if (isset($state['version']) && $state['version'] !== OutroDetector::VERSION) {
                throw new IntroAnalysisScratchMissing('The outro detector checkpoint version changed.');
            }
            if (($state['evidenceHashes'] ?? $evidence) !== $evidence) {
                $state = [];
            }
            $deadline = microtime(true) + 40;
            $continue = function () use ($claim, $deadline): bool {
                $this->cancellation->check();

                return microtime(true) < $deadline && $this->runs->current($claim);
            };
            if (isset($state['publicationResults'])) {
                $result = ['state' => $state, 'complete' => true, 'results' => $state['publicationResults']];
            } else {
                $result = $this->detector->advance(
                    $sources,
                    $state,
                    $continue,
                    fn (array $window): array => $this->runs->loadWindow($claim, $window['key'])
                );
            }
            foreach ($result['state']['failures'] ?? [] as $link => $failure) {
                if (!isset($result['state']['reportedFailures'][$link])) {
                    $this->logger->warning('Outro analysis skipped an undecodable source.', ['episodeLinkId' => $link, 'error' => $failure]);
                    $result['state']['reportedFailures'][$link] = true;
                }
            }
            $result['state']['hashes'] = $hashes;
            $result['state']['evidenceHashes'] = $evidence;
            if ($result['complete']) {
                $result['state']['publicationResults'] = array_slice($result['results'], 25, null, true);
                $result['results'] = array_slice($result['results'], 0, 25, true);
                $result['complete'] = $result['state']['publicationResults'] === [];
            }
            $this->cancellation->check();
            if (!$this->runs->finish($claim, $result['state'], $result['complete'], $result['results'])) {
                $this->runs->release($claim);
            }
        } catch (IntroAnalysisCapacityExceeded|JobCancelledException $error) {
            $this->runs->release($claim, true);
            throw $error;
        } catch (\Throwable $error) {
            $this->runs->release($claim, false, $error instanceof IntroAnalysisScratchMissing);
            throw $error;
        }

        return true;
    }
}
