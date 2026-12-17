<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity\Application\CommandHandler;

use App\Activity\Application\Command\ReportEpisodeCreditsCommand;
use App\Activity\Application\CommandHandler\ReportEpisodeCreditsHandler;
use App\Activity\Application\DTO\EpisodeAdvanceProgress;
use App\Activity\Application\Port\EpisodeAdvanceProgressPortInterface;
use App\Activity\Application\Port\ViewingMemberLockInterface;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\MemberViewingReadInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Party\Application\Port\WatchMembershipPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Fixtures\Catalog\PassThroughTransaction;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The episode's credits start at 880 seconds. Unless a case says otherwise, the member's next
 * episode plays from another file, where the member stopped 120 seconds in.
 */
final class ReportEpisodeCreditsHandlerTest extends TestCase
{
    private const string NOW = '2026-12-17T20:00:00+00:00';

    private Uuid $member;
    private PublicId $video;
    private PublicId $episode;
    private PublicId $nextVideo;
    private PublicId $nextEpisode;

    /** @var array{creditsStartSeconds: ?float, successorStartSeconds: ?float, successor: ?array{titleId: string, videoId: string, positionSeconds: float}} */
    private array $candidate;

    private bool $memberExists = true;

    /** @var list<Uuid> videos of a party the member follows */
    private array $partyVideos = [];

    /** @var list<EpisodeAdvanceProgress> */
    private array $credited = [];

    /** @var array<string, Uuid> */
    private array $videoUuids = [];

    protected function setUp(): void
    {
        $this->member = Uuid::v7();
        $this->video = new PublicId();
        $this->episode = new PublicId();
        $this->nextVideo = new PublicId();
        $this->nextEpisode = new PublicId();
        $this->candidate = [
            'creditsStartSeconds' => 880.0,
            'successorStartSeconds' => null,
            'successor' => ['titleId' => $this->nextEpisode->toString(), 'videoId' => $this->nextVideo->toString(), 'positionSeconds' => 120.0],
        ];
    }

    public function testTheMembersNextEpisodeInAnotherFileStartsWhereTheyStoppedIt(): void
    {
        $this->report(885.0, '2026-12-17T19:59:58+00:00');

        self::assertEquals(
            [new EpisodeAdvanceProgress(
                $this->member,
                $this->video,
                $this->episode,
                $this->nextVideo,
                $this->nextEpisode,
                new DateTimeImmutable('2026-12-17T19:59:58+00:00'),
                120.0,
            )],
            $this->credited,
        );
    }

    /** @return iterable<string, array{float, float}> */
    public static function positionsInTheSameFile(): iterable
    {
        yield 'before the next episode starts' => [890.0, 900.0];
        yield 'after the next episode started' => [905.0, 905.0];
    }

    #[DataProvider('positionsInTheSameFile')]
    public function testTheNextEpisodeInTheSameFileStartsAtItsStartOrWhereTheReportIsIfLater(float $position, float $seeded): void
    {
        $this->candidate['successor']['videoId'] = $this->video->toString();
        $this->candidate['successorStartSeconds'] = 900.0;

        $this->report($position);

        self::assertCount(1, $this->credited);
        self::assertSame($seeded, $this->credited[0]->targetPositionSeconds);
    }

    public function testAReportWithinASecondOfTheCreditsReachesThem(): void
    {
        $this->report(879.0);

        self::assertCount(1, $this->credited);
    }

    public function testAReportFromTheFutureCarriesTheTimeTheServerReceivedIt(): void
    {
        $this->report(885.0, '2026-12-18T08:00:00+00:00');

        self::assertEquals(new DateTimeImmutable(self::NOW), $this->credited[0]->acknowledgedAt);
    }

    public function testAMemberInAPartyThatPlaysTheEpisodeOrTheNextOneIsLeftToTheParty(): void
    {
        foreach ([$this->video, $this->nextVideo] as $played) {
            $this->partyVideos = [$this->videoUuid($played)];

            $this->report(885.0);
        }

        self::assertSame([], $this->credited);
    }

    /** @return iterable<string, array{\Closure(self): void, float, class-string<\Throwable>, string}> */
    public static function refusals(): iterable
    {
        $asItIs = static function (self $test): void {
        };
        yield 'more than a second before the credits' => [$asItIs, 878.5, ConflictException::class, 'The playback position has not reached the credits.'];
        yield 'no known credits' => [
            static function (self $test): void {
                $test->candidate['creditsStartSeconds'] = null;
            },
            885.0,
            ConflictException::class,
            'This episode has no attributable credits boundary.',
        ];
        yield 'no next episode' => [
            static function (self $test): void {
                $test->candidate['successor'] = null;
            },
            885.0,
            ConflictException::class,
            'The member has no next episode to advance to.',
        ];
        yield 'next episode in the same file without a start' => [
            static function (self $test): void {
                $test->candidate['successor']['videoId'] = $test->video->toString();
            },
            885.0,
            ConflictException::class,
            'The next episode has no attributable internal start.',
        ];
        yield 'account gone' => [
            static function (self $test): void {
                $test->memberExists = false;
            },
            885.0,
            NotFoundException::class,
            'The member no longer exists.',
        ];
    }

    /**
     * @param \Closure(self): void $arrange
     * @param class-string<\Throwable> $refusal
     */
    #[DataProvider('refusals')]
    public function testARefusedReportCreditsNothing(\Closure $arrange, float $position, string $refusal, string $message): void
    {
        $arrange($this);

        try {
            $this->report($position);
            self::fail('The report must be refused.');
        } catch (ConflictException|NotFoundException $refused) {
            self::assertInstanceOf($refusal, $refused);
            self::assertSame($message, $refused->getMessage());
        }
        self::assertSame([], $this->credited);
    }

    private function report(float $position, string $reportedAt = '2026-12-17T19:59:58+00:00'): void
    {
        $this->handler()(
            new ReportEpisodeCreditsCommand($this->member, $this->video, $this->episode, $position, new DateTimeImmutable($reportedAt)),
        );
    }

    private function handler(): ReportEpisodeCreditsHandler
    {
        $members = $this->createStub(ViewingMemberLockInterface::class);
        $members->method('hold')->willReturnCallback(fn (): bool => $this->memberExists);
        $catalog = $this->createStub(MemberViewingReadInterface::class);
        $catalog->method('successor')->willReturnCallback(fn (Uuid $member, PublicId $episode, PublicId $video): array => [
            'sourceEpisodeId' => $episode->toString(),
            'sourceVideoId' => $video->toString(),
            'fileHash' => 'revision',
            'sourceDurationSeconds' => 1000.0,
            'fileEndSourceEpisodeId' => $episode->toString(),
            'fileEndSuccessor' => null,
            ...$this->candidate,
        ]);
        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(LibraryReadScope::restricted([Uuid::v7()]));
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturnCallback(fn (Uuid $member, PublicId $video): WatchableVideo => new WatchableVideo($this->videoUuid($video), 1000.0, []));
        $parties = $this->createStub(WatchMembershipPortInterface::class);
        $parties->method('isWatching')->willReturnCallback(fn (Uuid $member, Uuid $video): bool => array_any($this->partyVideos, static fn (Uuid $played): bool => $played->equals($video)));
        $progress = $this->createStub(EpisodeAdvanceProgressPortInterface::class);
        $progress->method('acknowledge')->willReturnCallback(function (EpisodeAdvanceProgress $progress): void {
            $this->credited[] = $progress;
        });

        return new ReportEpisodeCreditsHandler(
            new PassThroughTransaction(),
            $members,
            $catalog,
            $scopes,
            $titles,
            $parties,
            $progress,
            new MockClock(self::NOW),
        );
    }

    /** The internal ID of the video with this public ID. */
    private function videoUuid(PublicId $video): Uuid
    {
        return $this->videoUuids[$video->toString()] ??= Uuid::v7();
    }
}
