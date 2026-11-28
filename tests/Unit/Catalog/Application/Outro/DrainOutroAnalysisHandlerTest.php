<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Outro;

use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroAudioExtractionException;
use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Application\Message\DrainIntroAnalysisMessage;
use App\Catalog\Application\MessageHandler\DrainIntroAnalysisHandler;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use RuntimeException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use App\Shared\Application\JobCancelledException;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use App\Catalog\Application\MessageHandler\DrainOutroAnalysisHandler;
use App\Catalog\Application\Model\IntroPlacement;
use App\Catalog\Application\Outro\OutroDetector;
use App\Catalog\Application\Outro\OutroEvidence;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Application\Port\OutroAnalysisRunStoreInterface;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DrainOutroAnalysisHandlerTest extends TestCase
{
    public function testPublicationResumesInBoundedBatchesIncludingUnknownDecisions(): void
    {
        $placements = [];
        for ($index = 0; $index < 30; ++$index) {
            $placements[] = self::placement($index === 29 ? [] : [['title' => 'End Credits', 'start' => 250.0, 'end' => 300.0]]);
        }
        $state = new stdClass();
        $state->value = [];
        $runs = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $runs->method('claim')->willReturnCallback(static fn (): array => ['library' => Uuid::v7()->toString(), 'season' => Uuid::v7()->toString(), 'state' => $state->value]);
        $runs->method('current')->willReturn(true);
        $counts = [];
        $completed = [];
        $published = [];
        $runs->expects(self::exactly(2))->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use ($state, &$counts, &$completed, &$published): bool {
            $state->value = $progress;
            $counts[] = count($results);
            $completed[] = $complete;
            $published = array_replace($published, $results);

            return true;
        });
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::never())->method('extract');
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $lookup->method('seasonPlacements')->willReturn($placements);
        $handler = new DrainOutroAnalysisHandler($runs, $lookup, new OutroDetector($extractor), $this->createStub(JobCancellationCheckpointInterface::class));
        for ($turn = 0; $turn < 2; ++$turn) {
            self::assertTrue($handler->runTurn());
        }
        self::assertSame([25, 5], $counts |> array_filter(...) |> array_values(...));
        self::assertTrue($completed[1]);
        self::assertCount(30, $published);
        self::assertNull($published[$placements[29]->linkId->toString()]);
        self::assertSame(OutroEvidence::hash($placements[0]), $state->value['evidenceHashes'][$placements[0]->linkId->toString()]);
    }

    public function testChangedEvidenceDiscardsQueuedOldPublication(): void
    {
        $placement = self::placement([['title' => 'End Credits', 'start' => 250.0, 'end' => 300.0]]);
        $link = $placement->linkId->toString();
        $runs = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $runs->method('claim')->willReturn(['library' => Uuid::v7()->toString(), 'season' => Uuid::v7()->toString(), 'state' => [
            'version' => OutroDetector::VERSION, 'evidenceHashes' => [$link => 'stale'],
            'publicationResults' => [$link => ['source' => 'chapter', 'startMs' => 100_000]],
        ]]);
        $runs->expects(self::once())->method('finish')->with(
            self::anything(),
            self::anything(),
            true,
            [$link => ['source' => 'chapter', 'startMs' => 250_000]]
        )->willReturn(true);
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $lookup->method('seasonPlacements')->willReturn([$placement]);
        $handler = new DrainOutroAnalysisHandler(
            $runs,
            $lookup,
            new OutroDetector($this->createStub(IntroAudioExtractorInterface::class)),
            $this->createStub(JobCancellationCheckpointInterface::class)
        );
        self::assertTrue($handler->runTurn());
    }

    public function testIntroFailureDoesNotStarveIndependentOutroWork(): void
    {
        $introRuns = $this->createMock(IntroAnalysisRunStoreInterface::class);
        $introRuns->expects(self::once())->method('claim')->willThrowException(new RuntimeException('Intro claim failed.'));
        $introRuns->method('pending')->willReturn(false);
        $outroRuns = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $outroRuns->expects(self::once())->method('claim')->willReturn(null);
        $outroRuns->method('pending')->willReturn(false);
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $cancellation = $this->createStub(JobCancellationCheckpointInterface::class);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $outro = new DrainOutroAnalysisHandler($outroRuns, $lookup, new OutroDetector($extractor), $cancellation);
        $handler = new DrainIntroAnalysisHandler(
            $introRuns,
            $lookup,
            new IntroDetector($extractor),
            $cancellation,
            $this->createStub(MessageBusInterface::class),
            $outro
        );
        $this->expectExceptionMessage('Intro claim failed.');
        $handler(new DrainIntroAnalysisMessage());
    }

    public function testBothTurnFailuresAreLoggedWithoutLosingTheWakeupOrFirstError(): void
    {
        $first = new RuntimeException('Intro failed.');
        $second = new RuntimeException('Outro failed.');
        $introRuns = $this->createMock(IntroAnalysisRunStoreInterface::class);
        $introRuns->expects(self::once())->method('claim')->willThrowException($first);
        $introRuns->expects(self::once())->method('pending')->willThrowException(new RuntimeException('Pending failed.'));
        $outroRuns = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $outroRuns->expects(self::once())->method('claim')->willThrowException($second);
        $outroRuns->expects(self::once())->method('pending')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $stages = [];
        $logger->expects(self::exactly(3))->method('error')->willReturnCallback(static function (string $message, array $context) use (&$stages): void {
            $stages[] = $context['stage'];
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->with(self::isInstanceOf(DrainIntroAnalysisMessage::class), self::countOf(1))
            ->willReturn(new Envelope(new DrainIntroAnalysisMessage()));
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $cancellation = $this->createStub(JobCancellationCheckpointInterface::class);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $outro = new DrainOutroAnalysisHandler($outroRuns, $lookup, new OutroDetector($extractor), $cancellation);
        $handler = new DrainIntroAnalysisHandler($introRuns, $lookup, new IntroDetector($extractor), $cancellation, $bus, $outro, $logger);
        try {
            $handler(new DrainIntroAnalysisMessage());
            self::fail('The first turn failure must remain visible to Messenger.');
        } catch (RuntimeException $error) {
            self::assertSame($first, $error);
        }
        self::assertSame(['intro', 'outro', 'intro_pending'], $stages);
    }

    public function testCancellationStartsNoSiblingWorkAndSchedulesNoWakeup(): void
    {
        $introRuns = $this->createMock(IntroAnalysisRunStoreInterface::class);
        $introRuns->expects(self::never())->method('claim');
        $introRuns->expects(self::never())->method('pending');
        $outroRuns = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $outroRuns->expects(self::never())->method('claim');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $cancellation = $this->createStub(JobCancellationCheckpointInterface::class);
        $cancellation->method('check')->willThrowException(JobCancelledException::forJob('cancelled-analysis'));
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $outro = new DrainOutroAnalysisHandler($outroRuns, $lookup, new OutroDetector($extractor), $cancellation);
        $handler = new DrainIntroAnalysisHandler($introRuns, $lookup, new IntroDetector($extractor), $cancellation, $bus, $outro);
        $this->expectException(JobCancelledException::class);
        $handler(new DrainIntroAnalysisMessage());
    }

    public function testTransientExtractionFailureReleasesClaimWithoutCompletingSeason(): void
    {
        $runs = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $runs->method('current')->willReturn(true);
        $runs->method('claim')->willReturn(['library' => Uuid::v7()->toString(), 'season' => Uuid::v7()->toString(), 'state' => []]);
        $runs->expects(self::once())->method('release')->with(self::anything(), false, false);
        $runs->expects(self::never())->method('finish');
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $lookup->method('seasonPlacements')->willReturn([self::placement([], true), self::placement([])]);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willThrowException(new IntroAudioExtractionException('Native worker unavailable.'));
        $handler = new DrainOutroAnalysisHandler($runs, $lookup, new OutroDetector($extractor), $this->createStub(JobCancellationCheckpointInterface::class));
        $this->expectExceptionMessage('Native worker unavailable.');
        $handler->runTurn();
    }

    public function testPermanentSourceFailureLogsOnceAndPublishesOtherEpisode(): void
    {
        $bad = self::placement([], true);
        $good = self::placement([['title' => 'End Credits', 'start' => 250.0, 'end' => 300.0]]);
        $state = new stdClass();
        $state->value = [];
        $runs = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $runs->method('current')->willReturn(true);
        $runs->method('claim')->willReturnCallback(static fn (): array => ['library' => Uuid::v7()->toString(), 'season' => Uuid::v7()->toString(), 'state' => $state->value]);
        $runs->expects(self::exactly(2))->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use ($state, $bad, $good): bool {
            $state->value = $progress;
            if ($complete) {
                self::assertSame([$bad->linkId->toString() => null, $good->linkId->toString() => ['source' => 'chapter', 'startMs' => 250_000]], $results);
            }

            return true;
        });
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $lookup->method('seasonPlacements')->willReturn([$bad, $good]);
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willThrowException(new IntroAudioExtractionException('Invalid data found when processing input', sourceFailure: true));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');
        $handler = new DrainOutroAnalysisHandler($runs, $lookup, new OutroDetector($extractor), $this->createStub(JobCancellationCheckpointInterface::class), $logger);
        self::assertTrue($handler->runTurn());
        self::assertTrue($handler->runTurn());
    }

    public function testOldDetectorCheckpointCannotFinishItsQueuedPublication(): void
    {
        $runs = $this->createMock(OutroAnalysisRunStoreInterface::class);
        $runs->method('claim')->willReturn(['library' => Uuid::v7()->toString(), 'season' => Uuid::v7()->toString(), 'state' => [
            'version' => 'obsolete', 'publicationResults' => [],
        ]]);
        $runs->expects(self::never())->method('finish');
        $runs->expects(self::once())->method('release')->with(self::anything(), false, true);
        $lookup = $this->createStub(IntroDecisionStoreInterface::class);
        $lookup->method('seasonPlacements')->willReturn([]);
        $handler = new DrainOutroAnalysisHandler(
            $runs,
            $lookup,
            new OutroDetector($this->createStub(IntroAudioExtractorInterface::class)),
            $this->createStub(JobCancellationCheckpointInterface::class)
        );
        $this->expectException(IntroAnalysisScratchMissing::class);
        $handler->runTurn();
    }

    /** @param list<array{title:string,start:float,end:float}> $chapters */
    private static function placement(array $chapters, bool $audio = false): IntroPlacement
    {
        $episode = Uuid::v7();

        return new IntroPlacement(
            Uuid::v7(),
            Uuid::v7(),
            $episode,
            Uuid::v7(),
            new PublicId(),
            new PublicId(),
            $episode->toString(),
            '/media/episode.mkv',
            ['chapters' => $chapters, 'audioStreams' => $audio ? [['streamIndex' => 0]] : []],
            300_000,
            Uuid::v7(),
            new PublicId(),
            1,
            'Episode',
            1,
            [['episodeId' => $episode->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1]]
        );
    }
}
