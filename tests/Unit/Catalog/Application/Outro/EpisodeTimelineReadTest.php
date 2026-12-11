<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Outro;

use App\Catalog\Application\Model\IntroPlacement;
use App\Catalog\Application\Model\OutroDecision;
use App\Catalog\Application\Outro\EpisodeTimelineRead;
use App\Catalog\Application\Outro\OutroDetector;
use App\Catalog\Application\Outro\OutroEvidence;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Application\Port\OutroDecisionStoreInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EpisodeTimelineReadTest extends TestCase
{
    public function testCurrentChapterPointAndInternalSuccessorUseFileTime(): void
    {
        $first = Uuid::v7();
        $second = Uuid::v7();
        $firstPublic = new PublicId();
        $secondPublic = new PublicId();
        $placement = self::placement($first, $firstPublic, [
            ['episodeId' => $first->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1],
            ['episodeId' => $second->toString(), 'seasonNumber' => 1, 'episodeNumber' => 2],
        ], [
            ['title' => 'S01E01', 'start' => 0.0, 'end' => 150.0],
            ['title' => 'S01E02', 'start' => 150.0, 'end' => 300.0],
        ], [$first->toString() => $firstPublic->toString(), $second->toString() => $secondPublic->toString()]);
        $result = $this->read($placement, self::decision($placement, 'chapter', 125_000));
        self::assertSame(125_000, $result['creditsStartMs']);
        self::assertSame(0, $result['episodeStartMs']);
        self::assertSame(150_000, $result['episodeEndMs']);
        self::assertSame(['episodePublicId' => $secondPublic->toString(), 'startMs' => 150_000, 'endMs' => 300_000], $result['ranges'][1]);
    }

    public function testValidatedVisualEvidenceIsServedButStaleEvidenceIsRejected(): void
    {
        $id = Uuid::v7();
        $placement = self::placement($id, new PublicId(), [['episodeId' => $id->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1]]);
        self::assertSame(250_000, $this->read($placement, self::decision($placement, 'fingerprint', 250_000))['creditsStartMs']);
        self::assertNull($this->read($placement, self::decision($placement, 'fingerprint', 250_000), false)['creditsStartMs']);
        self::assertSame(250_000, $this->read($placement, self::decision($placement, 'chapter', 250_000), false)['creditsStartMs']);
        $oldDetector = new OutroDecision($placement->linkId, $placement->fileHash, 'outro-chapter-reference-v1', 'fingerprint', 250_000, OutroEvidence::hash($placement), 1);
        self::assertNull($this->read($placement, $oldDetector)['creditsStartMs']);
        $stale = new OutroDecision($placement->linkId, $placement->fileHash, OutroDetector::VERSION, 'chapter', 250_000, str_repeat('0', 16), 1);
        self::assertNull($this->read($placement, $stale)['creditsStartMs']);
        self::assertSame(250_000, $this->read($placement, self::decision($placement, 'chapter', 250_000))['creditsStartMs']);
    }

    public function testADecisionCarriesThe64BitEvidenceDigestAndRefusesALongerOne(): void
    {
        $id = Uuid::v7();
        $placement = self::placement($id, new PublicId(), [['episodeId' => $id->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1]]);
        $evidence = OutroEvidence::hash($placement);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $evidence);
        self::assertSame($evidence, self::decision($placement, 'chapter', 250_000)->evidenceHash);

        $this->expectException(InvalidArgumentException::class);
        new OutroDecision($placement->linkId, $placement->fileHash, OutroDetector::VERSION, 'chapter', 250_000, str_repeat('a', 64), 1);
    }

    public function testUnqualifiedVersionUsesChapterEvidenceOnly(): void
    {
        $id = Uuid::v7();
        $placement = self::placement($id, new PublicId(), [['episodeId' => $id->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1]]);
        self::assertNull($this->read($placement, self::decision($placement, 'fingerprint', 250_000), null)['creditsStartMs']);
        self::assertSame(250_000, $this->read($placement, self::decision($placement, 'chapter', 250_000), null)['creditsStartMs']);
        self::assertNull($this->read($placement, self::decision($placement, 'fingerprint', 250_000), true, 'outro-audio-visual-v2')['creditsStartMs']);
        self::assertSame(250_000, $this->read($placement, self::decision($placement, 'chapter', 250_000), true, 'outro-audio-visual-v2')['creditsStartMs']);
    }

    public function testAmbiguousSharedFileKeepsBothBoundariesUnknown(): void
    {
        $id = Uuid::v7();
        $placement = self::placement($id, new PublicId(), [
            ['episodeId' => $id->toString(), 'seasonNumber' => 1, 'episodeNumber' => 1],
            ['episodeId' => Uuid::v7()->toString(), 'seasonNumber' => 1, 'episodeNumber' => 2],
        ]);
        $result = $this->read($placement, self::decision($placement, 'chapter', 125_000));
        self::assertNull($result['creditsStartMs']);
        self::assertNull($result['episodeStartMs']);
        self::assertSame([], $result['ranges']);
    }

    public function testUnavailablePlacementDoesNotDiscloseTimeline(): void
    {
        $placements = $this->createStub(IntroDecisionStoreInterface::class);
        $placements->method('findPlacement')->willReturn(null);
        $decisions = $this->createMock(OutroDecisionStoreInterface::class);
        $decisions->expects(self::never())->method('find');
        self::assertNull(new EpisodeTimelineRead($placements, $decisions)->forPlayback(new PublicId(), new PublicId(), LibraryReadScope::unrestricted()));
    }

    /** @return array<string,mixed> */
    private function read(IntroPlacement $placement, OutroDecision $decision, ?bool $qualified = true, ?string $qualifiedVersion = null): array
    {
        $placements = $this->createStub(IntroDecisionStoreInterface::class);
        $placements->method('findPlacement')->willReturn($placement);
        $decisions = $this->createStub(OutroDecisionStoreInterface::class);
        $decisions->method('find')->willReturn($decision);

        $reader = $qualified === null
            ? new EpisodeTimelineRead($placements, $decisions)
            : new EpisodeTimelineRead($placements, $decisions, $qualified, $qualifiedVersion ?? OutroDetector::VERSION);

        return $reader->forPlayback($placement->episodePublicId, $placement->videoPublicId, LibraryReadScope::unrestricted());
    }

    private static function decision(IntroPlacement $placement, string $source, int $start): OutroDecision
    {
        return new OutroDecision($placement->linkId, $placement->fileHash, OutroDetector::VERSION, $source, $start, OutroEvidence::hash($placement), 1);
    }

    /** @param list<array{episodeId:string,seasonNumber:int,episodeNumber:int}> $members
     * @param list<array{title:string,start:float,end:float}> $chapters
     * @param array<string,string> $publicIds
     */
    private static function placement(Uuid $episode, PublicId $episodePublic, array $members, array $chapters = [], array $publicIds = []): IntroPlacement
    {
        return new IntroPlacement(
            Uuid::v7(),
            Uuid::v7(),
            $episode,
            Uuid::v7(),
            $episodePublic,
            new PublicId(),
            'file-hash',
            '/media/episode.mkv',
            ['chapters' => $chapters],
            300_000,
            Uuid::v7(),
            new PublicId(),
            1,
            'Episode',
            1,
            $members,
            $publicIds
        );
    }
}
