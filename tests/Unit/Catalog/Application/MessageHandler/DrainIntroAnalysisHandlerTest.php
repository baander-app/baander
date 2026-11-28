<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\MessageHandler;

use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Application\MessageHandler\DrainIntroAnalysisHandler;
use App\Catalog\Application\Model\IntroPlacement;
use App\Catalog\Application\Port\IntroAnalysisRunStoreInterface;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use PHPUnit\Framework\MockObject\MockObject;
use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\IntroAudioExtractionException;

final class DrainIntroAnalysisHandlerTest extends TestCase
{
    public function testPublicationYieldsAfterTwentyFiveDecisions(): void
    {
        $placements = [];
        for ($episode = 1; $episode <= 30; ++$episode) {
            $placements[] = self::placement(Uuid::v7(), $episode, [['start' => 10.0, 'end' => 40.0, 'title' => 'Intro']]);
        }
        [$handler, $runs, $state] = $this->handler($placements);
        $counts = [];
        $completion = [];
        $runs->expects(self::exactly(4))->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use (&$counts, &$completion, $state): bool {
            $counts[] = count($results);
            $completion[] = $complete;
            $state->value = $progress;
            return true;
        });

        for ($turn = 0; $turn < 4; ++$turn) {
            self::assertTrue($handler->runTurn());
        }
        self::assertSame([25, 5, 25, 5], $counts);
        self::assertSame([false, false, false, true], $completion);
    }

    public function testChapterHeadingsAttributeTheOnlyOpeningToTheSecondEpisode(): void
    {
        $file = Uuid::v7();
        $chapters = [
            ['start' => 0.0, 'end' => 150.0, 'title' => 'S01E01'],
            ['start' => 150.0, 'end' => 300.0, 'title' => 'S01E02'],
            ['start' => 160.0, 'end' => 190.0, 'title' => 'Opening'],
        ];
        $firstId = Uuid::v7();
        $secondId = Uuid::v7();
        $episodes = [['episodeId' => $firstId->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1], ['episodeId' => $secondId->toString(), 'seasonNumber' => 1, 'episodeNumber' => 2]];
        $first = self::placement($file, 1, $chapters, $firstId, $episodes);
        $second = self::placement($file, 2, $chapters, $secondId, $episodes);
        [$handler, $runs, $state] = $this->handler([$first, $second]);
        $published = [];
        $runs->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use (&$published, $state): bool {
            $state->value = $progress;
            $published = array_replace($published, $results);
            return true;
        });
        for ($turn = 0; $turn < 4; ++$turn) {
            $handler->runTurn();
        }

        self::assertArrayNotHasKey($first->linkId->toString(), $published);
        self::assertSame(['source' => 'chapter', 'startMs' => 160_000, 'endMs' => 190_000], $published[$second->linkId->toString()]);
    }

    public function testOtherSeasonLinksPreventAssigningTheirIntroToTheCurrentEpisode(): void
    {
        $current = Uuid::v7();
        $other = Uuid::v7();
        $episodes = [['episodeId' => $current->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1], ['episodeId' => $other->toString(), 'seasonNumber' => 2, 'episodeNumber' => 1]];
        $chapters = [['start' => 0.0, 'end' => 150.0, 'title' => 'S01E01'], ['start' => 150.0, 'end' => 300.0, 'title' => 'S02E01'], ['start' => 170.0, 'end' => 190.0, 'title' => 'Opening']];
        $placement = self::placement(Uuid::v7(), 1, $chapters, $current, $episodes);
        [$handler, $runs, $state] = $this->handler([$placement]);
        $published = [];
        $runs->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use (&$published, $state): bool {
            $state->value = $progress;
            $published = array_replace($published, $results);
            return true;
        });
        $handler->runTurn();
        $handler->runTurn();
        self::assertSame([], $published);
    }

    public function testCrossSeasonFileKeepsEarlierIntroIndependentOfTheLaterOne(): void
    {
        $current = Uuid::v7();
        $other = Uuid::v7();
        $episodes = [['episodeId' => $current->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1], ['episodeId' => $other->toString(), 'seasonNumber' => 2, 'episodeNumber' => 1]];
        $chapters = [['start' => 0.0, 'end' => 150.0, 'title' => 'S01E01'], ['start' => 150.0, 'end' => 300.0, 'title' => 'S02E01'], ['start' => 20.0, 'end' => 40.0, 'title' => 'Opening'], ['start' => 170.0, 'end' => 190.0, 'title' => 'Opening']];
        $placement = self::placement(Uuid::v7(), 1, $chapters, $current, $episodes);
        [$handler, $runs, $state] = $this->handler([$placement]);
        $writes = [];
        $runs->expects(self::exactly(2))->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use ($placement, $state, &$writes): bool {
            $state->value = $progress;
            $writes[] = $results[$placement->linkId->toString()];
            return true;
        });
        self::assertTrue($handler->runTurn());
        self::assertTrue($handler->runTurn());
        self::assertSame([null, ['source' => 'chapter', 'startMs' => 20_000, 'endMs' => 40_000]], $writes);
    }

    public function testCorruptSourceDoesNotWithholdHealthyDecisionsOrReextractHealthyAudio(): void
    {
        $placements = [
            self::placement(Uuid::v7(), 1, [['start' => 10.0, 'end' => 40.0, 'title' => 'Intro']], audio: true, path: '/media/tv/chapter.mkv', durationMs: 180_000),
            self::placement(Uuid::v7(), 2, [], audio: true, path: '/media/tv/match-a.mkv', durationMs: 180_000),
            self::placement(Uuid::v7(), 3, [], audio: true, path: '/media/tv/match-b.mkv', durationMs: 180_000),
            self::placement(Uuid::v7(), 4, [], audio: true, path: '/media/tv/corrupt.mkv', durationMs: 180_000),
        ];
        $calls = [];
        $words = [];
        for ($index = 0; $index < 250; ++$index) {
            $words[] = crc32('theme-' . $index);
        }
        $extractor = $this->createMock(IntroAudioExtractorInterface::class);
        $extractor->expects(self::atLeastOnce())->method('extract')->willReturnCallback(static function (string $path) use (&$calls, $words): AudioFingerprint {
            $calls[$path] = ($calls[$path] ?? 0) + 1;
            if (str_ends_with($path, 'corrupt.mkv')) {
                throw new IntroAudioExtractionException('Damaged audio.');
            }
            return new AudioFingerprint($words, 123.0, 0.0, 'test');
        });
        [$handler, $runs, $state] = $this->handler($placements, $extractor);
        $published = [];
        $runs->method('finish')->willReturnCallback(static function (array $claim, array $progress, bool $complete, array $results) use (&$published, $state): bool {
            $state->value = $progress;
            $published = array_replace($published, $results);
            return true;
        });
        for ($turn = 0; $turn < 9; ++$turn) {
            $handler->runTurn();
        }
        self::assertSame('chapter', $published[$placements[0]->linkId->toString()]['source']);
        self::assertSame('fingerprint', $published[$placements[1]->linkId->toString()]['source']);
        self::assertSame('fingerprint', $published[$placements[2]->linkId->toString()]['source']);
        self::assertArrayNotHasKey($placements[3]->linkId->toString(), $published);
        self::assertSame(1, $calls['/media/tv/chapter.mkv']);
        self::assertSame(1, $calls['/media/tv/match-a.mkv']);
        self::assertSame(1, $calls['/media/tv/match-b.mkv']);
        self::assertGreaterThan(1, $calls['/media/tv/corrupt.mkv']);
    }

    public function testCapacityFailureStopsAutomaticRetriesForTheGeneration(): void
    {
        [$handler, $runs] = $this->handler([self::placement(Uuid::v7(), 1, [['start' => 10.0, 'end' => 40.0, 'title' => 'Intro']])]);
        $runs->expects(self::once())->method('finish')->willThrowException(new IntroAnalysisCapacityExceeded('Fingerprint budget exceeded.'));
        $runs->expects(self::once())->method('release')->with(self::anything(), true);
        $this->expectException(IntroAnalysisCapacityExceeded::class);
        $handler->runTurn();
    }

    /**
     * @param list<IntroPlacement> $placements
     * @return array{DrainIntroAnalysisHandler, IntroAnalysisRunStoreInterface&MockObject, \stdClass}
     */
    private function handler(array $placements, ?IntroAudioExtractorInterface $extractor = null): array
    {
        $state = new \stdClass();
        $state->value = [];
        $runs = $this->createMock(IntroAnalysisRunStoreInterface::class);
        $runs->expects(self::atLeastOnce())->method('claim')->willReturnCallback(static fn (): array => ['library' => Uuid::v7()->toString(), 'season' => Uuid::v7()->toString(), 'token' => Uuid::v7()->toString(), 'generation' => 1, 'state' => $state->value]);
        $runs->method('current')->willReturn(true);
        $decisions = $this->createStub(IntroDecisionStoreInterface::class);
        $decisions->method('seasonPlacements')->willReturn($placements);
        if ($extractor === null) {
            $extractor = $this->createMock(IntroAudioExtractorInterface::class);
            $extractor->expects(self::never())->method('extract');
        }
        return [new DrainIntroAnalysisHandler($runs, $decisions, new IntroDetector($extractor), $this->createStub(JobCancellationCheckpointInterface::class), $this->createStub(MessageBusInterface::class)), $runs, $state];
    }

    /**
     * @param list<array{start:float,end:float,title:string}> $chapters
     * @param list<array{episodeId:string,seasonNumber:?int,episodeNumber:?int}> $fileEpisodes
     */
    private static function placement(Uuid $file, int $episodeNumber, array $chapters, ?Uuid $episodeId = null, array $fileEpisodes = [], bool $audio = false, string $path = '/media/tv/episode.mkv', int $durationMs = 300_000): IntroPlacement
    {
        $episodeId ??= Uuid::v7();
        $fileEpisodes = $fileEpisodes === [] ? [['episodeId' => $episodeId->toString(), 'seasonNumber' => 1, 'episodeNumber' => $episodeNumber]] : $fileEpisodes;
        return new IntroPlacement(Uuid::v7(), Uuid::v7(), $episodeId, $file, new PublicId(), new PublicId(), $file->toString(), $path, ['chapters' => $chapters, 'audioStreams' => $audio ? [['streamIndex' => 1, 'isDefault' => true]] : []], $durationMs, Uuid::v7(), new PublicId(), $episodeNumber, 'Episode', 1, $fileEpisodes);
    }
}
