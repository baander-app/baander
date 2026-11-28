<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity\Infrastructure\Doctrine;

use App\Activity\Application\DTO\EpisodeAdvanceProgress as Advance;
use App\Activity\Application\Port\SeriesViewingProgressPortInterface;
use App\Activity\Domain\Model\WatchedMark;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Activity\Infrastructure\Doctrine\EpisodeAdvanceProgress;
use App\Catalog\Application\Dto\WatchableTarget;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EpisodeAdvanceProgressTest extends TestCase
{
    /** @return iterable<string,array{?float,bool}> */
    public static function completionPositions(): iterable
    {
        yield 'early credits mark only departing episode' => [null, false];
        yield 'full file marks both linked episodes' => [100.0, true];
    }

    #[DataProvider('completionPositions')]
    public function testCompletionUsesTheSourceFileTargetsAndOrdinaryThreshold(?float $sourcePosition, bool $fullFile): void
    {
        $member = new Uuid();
        $first = new Uuid();
        $second = new Uuid();
        $seriesId = new Uuid();
        $sourceVideo = new Uuid();
        $targetVideo = new Uuid();
        $now = new DateTimeImmutable('2026-11-28T23:30:00Z');
        $source = new WatchableVideo($sourceVideo, 100.0, [new WatchableTarget('episode', $first), new WatchableTarget('episode', $second)], new Uuid(), $first, null, $seriesId, $second);
        $target = new WatchableVideo($targetVideo, 100.0, [], new Uuid(), new Uuid(), null, $seriesId);
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturnOnConsecutiveCalls($source, $target);
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturn(new Uuid()->toString());
        $positions = $this->createMock(ResumePositionRepositoryInterface::class);
        $positions->expects(self::once())->method('clear')->with($member, [$sourceVideo], $now);
        $marks = $this->createMock(WatchedMarkRepositoryInterface::class);
        $marks->expects(self::once())->method('saveMany')->with(self::callback(
            static fn(array $values): bool => array_map(static fn(WatchedMark $mark): string => $mark->getEpisodeId()->toString(), $values)
                === ($fullFile ? [$first->toString(), $second->toString()] : [$first->toString()]),
        ));
        $series = $this->createMock(SeriesViewingProgressPortInterface::class);
        $series->expects(self::once())->method('recordPlayback')->with($member, $seriesId, $now, $fullFile ? $second : $first);
        new EpisodeAdvanceProgress($connection, $titles, $positions, $marks, $series)->acknowledge(new Advance(
            $member, new PublicId(), new PublicId(), new PublicId(), new PublicId(), $now, 0.0, $sourcePosition,
        ));
    }

    public function testClaimedFullFileCompletionAtTheThresholdCannotWriteMarks(): void
    {
        $seriesId = new Uuid();
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturnOnConsecutiveCalls(
            new WatchableVideo(new Uuid(), 100.0, [], new Uuid(), new Uuid(), null, $seriesId),
            new WatchableVideo(new Uuid(), 100.0, [], new Uuid(), new Uuid(), null, $seriesId),
        );
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::never())->method('fetchOne');
        $marks = $this->createMock(WatchedMarkRepositoryInterface::class);
        $marks->expects(self::never())->method('saveMany');
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('observed completed source file');
        new EpisodeAdvanceProgress($connection, $titles, $this->createStub(ResumePositionRepositoryInterface::class), $marks, $this->createStub(SeriesViewingProgressPortInterface::class))->acknowledge(new Advance(
            new Uuid(), new PublicId(), new PublicId(), new PublicId(), new PublicId(), new DateTimeImmutable(), 0.0, 90.0,
        ));
    }
}
