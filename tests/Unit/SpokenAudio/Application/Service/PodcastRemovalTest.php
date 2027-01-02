<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Application\Service;

use App\Shared\Application\Exception\LockWaitFault;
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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

final class PodcastRemovalTest extends TestCase
{
    /** The subscription has ended by then, so whoever ended it is not told of a failure, and the files of what is gone go too. */
    public function testWhatIsInUseAllTheTimeIsLeftToTheNextRun(): void
    {
        [$library, $show] = [new Uuid(), new Uuid()];
        $turns = 0;
        $feeds = $this->createMock(PodcastFeedStoreInterface::class);
        $feeds->expects(self::once())->method('remove')->with($show);
        $feeds->method('lockSome')->willReturnCallback(static function () use (&$turns): \Closure {
            return ++$turns === 1
                ? static fn (): RemovedEpisodes => new RemovedEpisodes(['molen'], [])
                : throw new class ('canceling statement due to lock timeout') extends RuntimeException implements LockWaitFault {};
        });
        $files = $this->createMock(EpisodeFilesInterface::class);
        $files->expects(self::once())->method('drop')->with($library, ['molen']);
        $covers = new ReflectionClass(PodcastCovers::class)->newInstanceWithoutConstructor();
        new ReflectionClass(PodcastCovers::class)->getProperty('store')->setValue($covers, $this->createStub(PodcastCoverStoreInterface::class));
        new ReflectionClass(PodcastCovers::class)->getProperty('covers')->setValue($covers, new ReflectionClass(CoverImages::class)->newInstanceWithoutConstructor());
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::anything(), self::callback(static fn (array $context): bool => $context['show'] === $show->toString()));

        new PodcastRemoval(
            $this->createStub(PodcastRepositoryInterface::class),
            $feeds,
            $files,
            $covers,
            Deletions::withoutLock(new PassThroughTransaction()),
            new DeletionInParts($this->createStub(SleeperInterface::class), new MockClock()),
            $logger,
        )->remove($library, $show);

        self::assertGreaterThan(2, $turns);
    }
}
