<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media\Application\Service;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Service\PlaybackMediaAccess;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaReadScope;
use App\Tests\Fixtures\Media\InMemorySpokenItems;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlaybackMediaAccessTest extends TestCase
{
    #[DataProvider('trackScopes')]
    public function testTrackAuthorizationUsesCurrentOwnerScope(string $scopeKind, bool $exists, bool $allowed): void
    {
        $owner = new Uuid();
        $track = new PublicId();
        $library = new Uuid();
        $scope = match ($scopeKind) {
            'admin' => LibraryReadScope::unrestricted(),
            'member' => LibraryReadScope::restricted([$library]),
            'other' => LibraryReadScope::restricted([new Uuid()]),
            default => LibraryReadScope::none(),
        };
        $scopes = $this->createMock(MediaReadScopeProviderInterface::class);
        $scopes->expects(self::once())->method('forUser')->with($owner)->willReturn(MediaReadScope::authenticated($owner, $scope));
        $streams = $this->createMock(StreamPortInterface::class);
        $streams->expects(self::once())->method('getLibraryIdForTrack')->with($track)->willReturn($exists ? $library : null);
        $streams->expects(self::never())->method('resolveTrackPath');
        $streams->expects(self::never())->method('getTrackMetadata');
        if (!$allowed) {
            $this->expectException(ConflictException::class);
            $this->expectExceptionMessage('Playback media is unavailable.');
        }
        new PlaybackMediaAccess($scopes, $streams, $this->createStub(VideoPortInterface::class), $this->noParty(), new InMemorySpokenItems())->assertTrackAccess($owner, $track);
        if ($allowed) {
            self::assertTrue($scope->allows($library));
        }
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function trackScopes(): iterable
    {
        yield 'member' => ['member', true, true];
        yield 'administrator' => ['admin', true, true];
        yield 'missing for administrator' => ['admin', false, false];
        yield 'missing for member' => ['member', false, false];
        yield 'revoked' => ['none', true, false];
        yield 'different library' => ['other', true, false];
    }

    #[DataProvider('videoVisibility')]
    public function testVideoAuthorizationDelegatesScopedExistence(bool $visible): void
    {
        $owner = new Uuid();
        $video = new PublicId();
        $scope = LibraryReadScope::restricted([new Uuid()]);
        $scopes = $this->createMock(MediaReadScopeProviderInterface::class);
        $scopes->expects(self::once())->method('forUser')->with($owner)->willReturn(MediaReadScope::authenticated($owner, $scope));
        $videos = $this->createMock(VideoPortInterface::class);
        $videos->expects(self::once())->method('isVisibleByPublicId')->with($video, $scope)->willReturn($visible);
        if (!$visible) {
            $this->expectException(ConflictException::class);
            $this->expectExceptionMessage('Playback media is unavailable.');
        }
        new PlaybackMediaAccess($scopes, $this->createStub(StreamPortInterface::class), $videos, $this->noParty(), new InMemorySpokenItems())->assertVideoAccess($owner, $video);
    }

    /** @return iterable<string, array{bool}> */
    public static function videoVisibility(): iterable
    {
        yield 'visible' => [true];
        yield 'missing or inaccessible' => [false];
    }

    public function testAPartyIsAskedOnlyAfterTheOwnersLibrariesRefuseAndThenDecides(): void
    {
        $owner = new Uuid();
        $party = new PublicId();
        $video = Video::create('/media/party.mkv', 'hash');
        $videoId = $video->getId();
        $own = LibraryReadScope::restricted([new Uuid()]);
        $granted = LibraryReadScope::restricted([new Uuid()]);
        $grant = new PartyPlaybackGrant(new Uuid(), $party, new Uuid(), $videoId);
        $scopes = $this->createStub(MediaReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(MediaReadScope::authenticated($owner, $own));
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('isVisibleByPublicId')->willReturnOnConsecutiveCalls(true, false, false);
        $videos->method('findByPublicId')->willReturn($video);
        $parties = $this->createMock(PartyPlaybackGrantPortInterface::class);
        $parties->expects(self::exactly(2))->method('grant')->with($owner, $party, $videoId)->willReturnOnConsecutiveCalls($grant, null);
        $parties->expects(self::once())->method('videoScope')->with($grant)->willReturn($granted);
        $access = new PlaybackMediaAccess($scopes, $this->createStub(StreamPortInterface::class), $videos, $parties, new InMemorySpokenItems());

        self::assertSame($own, $access->videoScope($owner, new PublicId(), $party));
        self::assertSame($granted, $access->videoScope($owner, new PublicId(), $party));
        $this->expectException(ConflictException::class);
        $access->videoScope($owner, new PublicId(), $party);
    }

    public function testATrackOutsideTheOwnersLibrariesPlaysOnlyThroughTheNamedPartysGrant(): void
    {
        $owner = new Uuid();
        $party = new PublicId();
        $track = new PublicId();
        $song = new Uuid();
        $scopes = $this->createStub(MediaReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(MediaReadScope::authenticated($owner, LibraryReadScope::none()));
        $streams = $this->createStub(StreamPortInterface::class);
        $streams->method('getLibraryIdForTrack')->willReturn(new Uuid());
        $streams->method('getTrackId')->willReturn($song);
        $parties = $this->createMock(PartyPlaybackGrantPortInterface::class);
        $parties->expects(self::exactly(2))->method('grant')->with($owner, $party, $song)
            ->willReturnOnConsecutiveCalls(new PartyPlaybackGrant(new Uuid(), $party, new Uuid(), $song), null);
        $access = new PlaybackMediaAccess($scopes, $streams, $this->createStub(VideoPortInterface::class), $parties, new InMemorySpokenItems());

        $access->assertTrackAccess($owner, $track, $party);
        try {
            $access->assertTrackAccess($owner, $track);
            self::fail('A request that names no party was admitted.');
        } catch (ConflictException) {
        }
        $this->expectException(ConflictException::class);
        $access->assertTrackAccess($owner, $track, $party);
    }

    /** @param list<string> $stored */
    #[DataProvider('queues')]
    public function testAQueueIsPlayableWhenEveryTrackIsInTheOwnersLibraries(array $stored, bool $allowed): void
    {
        $owner = new Uuid();
        $own = new Uuid();
        $tracks = [new PublicId(), new PublicId()];
        $libraries = [];
        foreach ($stored as $index => $where) {
            $libraries[$tracks[$index]->toString()] = $where === 'own' ? $own : new Uuid();
        }
        $scopes = $this->createMock(MediaReadScopeProviderInterface::class);
        $scopes->expects(self::once())->method('forUser')->willReturn(MediaReadScope::authenticated($owner, LibraryReadScope::restricted([$own])));
        $streams = $this->createMock(StreamPortInterface::class);
        $streams->expects(self::once())->method('getLibraryIdsForTracks')->with($tracks)->willReturn($libraries);
        if (!$allowed) {
            $this->expectException(ConflictException::class);
        }

        new PlaybackMediaAccess($scopes, $streams, $this->createStub(VideoPortInterface::class), $this->noParty(), new InMemorySpokenItems())->assertTracksAccess($owner, $tracks);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function queues(): iterable
    {
        yield 'all in the owner\'s library' => [['own', 'own'], true];
        yield 'one in another library' => [['own', 'other'], false];
        yield 'one missing' => [['own'], false];
    }

    /** A request that names no party never consults a party's grant. */
    private function noParty(): PartyPlaybackGrantPortInterface
    {
        $parties = $this->createMock(PartyPlaybackGrantPortInterface::class);
        $parties->expects(self::never())->method(self::anything());

        return $parties;
    }
}
