<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Application\Service;

use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\RetryableFault;
use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\RemovedEpisodes;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\PodcastCoverStoreInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Service\CoverImages;
use App\SpokenAudio\Application\Service\PodcastCovers;
use App\SpokenAudio\Application\Service\PodcastRemoval;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\Tests\Fixtures\Shared\Deletions;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

final class PodcastRemovalTest extends TestCase
{
    /** @return iterable<string, array{\Throwable}> */
    public static function faults(): iterable
    {
        yield 'a lock that others hold' => [new class ('canceling statement due to lock timeout') extends RuntimeException implements LockWaitFault {}];
        yield 'no free connection to the database' => [new class ('query_wait_timeout') extends RuntimeException implements RetryableFault {}];
    }

    /** The subscription has ended by then, so whoever ended it is not told of a failure, and the files of what is gone go too. */
    #[DataProvider('faults')]
    public function testWhatIsInTheWayAllTheTimeLeavesTheRestToTheNextRun(\Throwable $fault): void
    {
        [$library, $show] = [new Uuid(), new Uuid()];
        $turns = 0;
        $feeds = $this->createMock(PodcastFeedStoreInterface::class);
        $feeds->expects(self::once())->method('remove')->with($show);
        $feeds->method('lockSome')->willReturnCallback(static function () use (&$turns, $fault): \Closure {
            return ++$turns === 1
                ? static fn (): RemovedEpisodes => new RemovedEpisodes(['molen'], [])
                : throw $fault;
        });
        $files = $this->createMock(EpisodeFilesInterface::class);
        $files->expects(self::once())->method('drop')->with($library, ['molen']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::anything(), self::callback(static fn (array $context): bool => $context['show'] === $show->toString()));

        $this->removal($feeds, $files, $logger)->remove($library, $show);

        self::assertGreaterThan(1, $turns);
    }

    public function testAPodcastThatFailsHoldsUpNoOther(): void
    {
        [$library, $failing, $next] = [new Uuid(), new Uuid(), new Uuid()];
        $seen = [];
        $feeds = $this->createStub(PodcastFeedStoreInterface::class);
        $feeds->method('withoutFeed')->willReturn([[$library, $failing], [$library, $next]]);
        $feeds->method('lockSome')->willReturnCallback(static function (Uuid $show) use (&$seen, $failing): ?\Closure {
            $seen[] = $show;

            return $show === $failing ? throw new RuntimeException('The disk is full.') : null;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), self::callback(static fn (array $context): bool => $context['show'] === $failing->toString()));

        $this->removal($feeds, $this->createStub(EpisodeFilesInterface::class), $logger)->finish();

        self::assertSame([$failing, $next], $seen);
    }

    private function removal(PodcastFeedStoreInterface $feeds, EpisodeFilesInterface $files, LoggerInterface $logger): PodcastRemoval
    {
        $covers = new ReflectionClass(PodcastCovers::class)->newInstanceWithoutConstructor();
        new ReflectionClass(PodcastCovers::class)->getProperty('store')->setValue($covers, $this->createStub(PodcastCoverStoreInterface::class));
        new ReflectionClass(PodcastCovers::class)->getProperty('covers')->setValue(
            $covers,
            new CoverImages($this->createStub(StoragePortInterface::class), $this->createStub(ImagePortInterface::class), $logger),
        );

        return new PodcastRemoval(
            $this->createStub(PodcastRepositoryInterface::class),
            $feeds,
            $files,
            $covers,
            Deletions::withoutLock(new PassThroughTransaction()),
            new DeletionInParts($this->createStub(SleeperInterface::class), new MockClock()),
            $logger,
        );
    }
}
