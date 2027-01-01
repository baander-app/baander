<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity\Application\CommandHandler;

use App\Tests\Fixtures\Activity\PresentMembers;
use App\Activity\Application\Command\RecordPartyHistoryCommand;
use App\Activity\Application\Command\RecordPlayCommand;
use App\Activity\Application\CommandHandler\RecordPartyHistoryHandler;
use App\Activity\Application\Port\SongPlayRowsInterface;
use App\Activity\Domain\Model\WatchedMark;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Catalog\Application\Dto\WatchableTarget;
use App\Catalog\Application\Dto\WatchableTargets;
use App\Catalog\Application\Port\SongLookupInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Unit\Party\Application\PartySettings;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A party item played to its end, recorded for the members who followed it. Anna counts party
 * playback in her history, as a new account does; Ben turned that off. The writes are kept in
 * memory, and so is the transaction they ran in.
 */
final class RecordPartyHistoryHandlerTest extends TestCase
{
    private PartySettings $settings;
    private Uuid $anna;
    private Uuid $ben;
    private DateTimeImmutable $endedAt;
    /** @var array<string, ?WatchableTargets> what each member's own libraries hold of the video, by member ID */
    private array $owned = [];
    /** @var array<string, LibraryReadScope> by member ID */
    private array $scopes = [];
    /** @var list<string> the members asked about the video */
    private array $askedAboutVideo = [];
    /** @var list<WatchedMark> */
    private array $marks = [];
    /** @var list<array{string, list<string>, DateTimeImmutable}> each cleared member, their videos and the instant */
    private array $cleared = [];
    /** @var list<array{string, list<string>}> each song whose play rows were locked, and the members */
    private array $lockedPlays = [];
    /** @var list<RecordPlayCommand> */
    private array $plays = [];
    private int $transactions = 0;
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        $this->settings = new PartySettings();
        [$this->anna, $this->ben] = [Uuid::v7(), Uuid::v7()];
        $this->settings->setForUser($this->ben, 'party.count_in_history', false);
        $this->endedAt = new DateTimeImmutable('2026-12-12T20:40:00.250000+00:00');
    }

    public function testAVideoIsMarkedWatchedAtItsEndForMembersWhoCountPartyPlaybackAndTheirPositionsAreCleared(): void
    {
        $episode = Uuid::v7();
        $video = Uuid::v7();
        $otherVersion = Uuid::v7();
        $this->owned[$this->anna->toString()] = new WatchableTargets([new WatchableTarget('episode', $episode)], [$video, $otherVersion]);

        $this->handle(new RecordPartyHistoryCommand([$this->anna, $this->ben], $video, null, $this->endedAt));

        self::assertSame([$this->anna->toString()], $this->askedAboutVideo, 'Ben does not count party playback.');
        self::assertCount(1, $this->marks);
        self::assertTrue($this->marks[0]->getUserId()->equals($this->anna));
        self::assertTrue($this->marks[0]->getEpisodeId()?->equals($episode));
        self::assertEquals($this->endedAt, $this->marks[0]->getWatchedAt());
        self::assertEquals([[$this->anna->toString(), [$video->toString(), $otherVersion->toString()], $this->endedAt]], $this->cleared);
        self::assertSame(1, $this->transactions);
    }

    /** Each waits for the other's writes about the title, and two parties can have the same members. */
    public function testTheMembersAreTakenInTheOrderOfTheirIds(): void
    {
        $this->handle(new RecordPartyHistoryCommand([$cleo = Uuid::v7(), $this->anna], Uuid::v7(), null, $this->endedAt));

        self::assertSame([$this->anna->toString(), $cleo->toString()], $this->askedAboutVideo);
    }

    public function testAMemberWhoseAccountIsGoneIsLeftOutAndTheOthersAreRecorded(): void
    {
        [$gone, $video] = [Uuid::v7(), Uuid::v7()];
        $targets = new WatchableTargets([new WatchableTarget('episode', Uuid::v7())], [$video]);
        $this->owned = [$gone->toString() => $targets, $this->anna->toString() => $targets];

        $this->handle(new RecordPartyHistoryCommand([$gone, $this->anna], $video, null, $this->endedAt), gone: $gone);

        self::assertSame([$this->anna->toString()], array_map(static fn (WatchedMark $mark): string => $mark->getUserId()->toString(), $this->marks));
        self::assertSame([$this->anna->toString()], array_column($this->cleared, 0));
    }

    public function testAMovieIsMarkedAsAMovie(): void
    {
        $movie = Uuid::v7();
        $video = Uuid::v7();
        $this->owned[$this->anna->toString()] = new WatchableTargets([new WatchableTarget('movie', $movie)], [$video]);

        $this->handle(new RecordPartyHistoryCommand([$this->anna], $video, null, $this->endedAt));

        self::assertCount(1, $this->marks);
        self::assertTrue($this->marks[0]->getMovieId()?->equals($movie));
        self::assertNull($this->marks[0]->getEpisodeId());
    }

    public function testAVideoOutsideTheMembersOwnLibrariesWritesNothingForThem(): void
    {
        $video = Uuid::v7();
        $this->owned[$this->anna->toString()] = null;

        $this->handle(new RecordPartyHistoryCommand([$this->anna], $video, null, $this->endedAt));

        self::assertSame([$this->anna->toString()], $this->askedAboutVideo);
        self::assertSame([], $this->marks);
        self::assertSame([], $this->cleared);
    }

    public function testASongEntersTheListeningHistoryOfMembersWhoCountPartyPlaybackAndSeeItInTheirOwnLibraries(): void
    {
        $cleo = Uuid::v7();
        $song = Uuid::v7();
        $library = Uuid::v7();
        $this->scopes[$this->anna->toString()] = LibraryReadScope::restricted([$library]);
        $this->scopes[$this->ben->toString()] = LibraryReadScope::restricted([$library]);
        $this->scopes[$cleo->toString()] = LibraryReadScope::restricted([Uuid::v7()]);

        $this->handle(new RecordPartyHistoryCommand([$this->anna, $this->ben, $cleo], null, $song, $this->endedAt), $song, $library);

        self::assertCount(1, $this->plays, 'Ben does not count party playback, and Cleo cannot see the song.');
        self::assertTrue($this->plays[0]->getUserId()->equals($this->anna));
        self::assertTrue($this->plays[0]->getSongId()?->equals($song));
        self::assertNull($this->plays[0]->getMovieId());
        self::assertSame([[$song->toString(), [$this->anna->toString(), $cleo->toString()]]], $this->lockedPlays, 'One statement locks the rows of everyone who may be recorded.');
        self::assertSame([], $this->marks);
    }

    public function testNoMemberWhoCountsPartyPlaybackOpensNoTransaction(): void
    {
        $this->handle(new RecordPartyHistoryCommand([$this->ben], Uuid::v7(), null, $this->endedAt));

        self::assertSame(0, $this->transactions);
        self::assertSame([], $this->askedAboutVideo);
    }

    private function handle(RecordPartyHistoryCommand $command, ?Uuid $song = null, ?Uuid $songLibrary = null, ?Uuid $gone = null): void
    {
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forVideo')->willReturnCallback(function (Uuid $member, Uuid $video): ?WatchableTargets {
            self::assertTrue($this->inTransaction, 'The titles are locked in the caller\'s transaction.');
            $this->askedAboutVideo[] = $member->toString();

            return $this->owned[$member->toString()] ?? null;
        });

        $marks = $this->createStub(WatchedMarkRepositoryInterface::class);
        $marks->method('saveMany')->willReturnCallback(function (array $saved): void {
            self::assertTrue($this->inTransaction);
            array_push($this->marks, ...$saved);
        });

        $positions = $this->createStub(ResumePositionRepositoryInterface::class);
        $positions->method('clear')->willReturnCallback(function (Uuid $member, array $videos, DateTimeImmutable $at): void {
            self::assertTrue($this->inTransaction);
            $this->cleared[] = [$member->toString(), array_map(static fn (Uuid $video): string => $video->toString(), $videos), $at];
        });

        $scopes = $this->createStub(LibraryReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturnCallback(fn (Uuid $member): LibraryReadScope => $this->scopes[$member->toString()] ?? LibraryReadScope::none());

        $songs = $this->createStub(SongLookupInterface::class);
        $songs->method('visibleSongIds')->willReturnCallback(static fn (array $ids, LibraryReadScope $scope): array => array_values(array_filter(
            $ids,
            static fn (Uuid $id): bool => $song !== null && $id->equals($song) && $songLibrary !== null && $scope->allows($songLibrary),
        )));

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            self::assertTrue($this->inTransaction);
            self::assertInstanceOf(RecordPlayCommand::class, $message);
            self::assertCount(1, $this->lockedPlays, 'The rows are locked before the first play.');
            $this->plays[] = $message;

            return new Envelope($message);
        });

        $plays = $this->createStub(SongPlayRowsInterface::class);
        $plays->method('lock')->willReturnCallback(function (Uuid $song, array $members): array {
            self::assertTrue($this->inTransaction);
            $this->lockedPlays[] = [$song->toString(), array_map(static fn (Uuid $member): string => $member->toString(), $members)];

            return [];
        });

        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            ++$this->transactions;
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
            }
        });

        $handler = new RecordPartyHistoryHandler(
            $this->settings->userSettings(),
            new PresentMembers(...array_filter([$gone])),
            $titles,
            $marks,
            $positions,
            $plays,
            $scopes,
            $songs,
            $bus,
            $transaction,
        );
        $handler($command);
    }
}
