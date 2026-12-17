<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\LiveUpdates;

use App\Auth\Application\DTO\CurrentUserAuthority;
use App\Auth\Application\Port\CurrentUserAuthorityReader;
use App\Library\Application\Port\LibraryAudienceReader;
use App\Playlist\Application\Port\PlaylistAudienceReader;
use App\Shared\Application\LiveUpdates\LivePipelineHealth;
use App\Shared\Application\LiveUpdates\LiveRevisionStore;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\LiveUpdates\DoctrineLiveSnapshotReader;
use App\Shared\Infrastructure\LiveUpdates\LiveConnectionState;
use App\Shared\Interface\Resource\LiveRecoveryResource;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class LiveAuthorizationFingerprintTest extends TestCase
{
    public function testARoleChangeChangesTheFingerprintAndResetsTheOpenConnection(): void
    {
        $principal = Uuid::v7();
        $roles = ['ROLE_USER'];
        $authority = $this->createStub(CurrentUserAuthorityReader::class);
        $authority->method('read')->willReturnCallback(static function () use (&$roles): CurrentUserAuthority {
            return new CurrentUserAuthority($roles, false);
        });
        $libraries = $this->createStub(LibraryAudienceReader::class);
        $libraries->method('readableLibraryIds')->willReturn([Uuid::v7()->toString()]);
        $playlists = $this->createStub(PlaylistAudienceReader::class);
        $playlists->method('readablePlaylistIds')->willReturn([]);
        $revisions = $this->createStub(LiveRevisionStore::class);
        $revisions->method('revisions')->willReturn([]);
        $revisions->method('health')->willReturn(new LivePipelineHealth(null));
        $reader = new DoctrineLiveSnapshotReader($this->createStub(Connection::class), $authority, $libraries, $playlists, $revisions);
        $state = new LiveConnectionState($principal, true);

        $member = $reader->read($principal);
        $ready = $state->observe($member)[0]->toArray();
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $member->authorizationFingerprint);
        self::assertSame('live.ready', $ready['type']);
        self::assertSame($member->authorizationFingerprint, $ready['authorizationFingerprint']);
        self::assertSame($member->authorizationFingerprint, LiveRecoveryResource::from($member)['authorizationFingerprint']);
        self::assertSame([], $state->observe($reader->read($principal)), 'An unchanged authority reads the same fingerprint.');

        $roles = ['ROLE_USER', 'ROLE_ADMIN'];
        $administrator = $reader->read($principal);
        $frames = $state->observe($administrator);

        self::assertNotSame($member->authorizationFingerprint, $administrator->authorizationFingerprint);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $administrator->authorizationFingerprint);
        self::assertSame(['live.reset'], array_map(static fn($frame): string => $frame->toArray()['type'], $frames));
        self::assertSame($administrator->authorizationFingerprint, $frames[0]->toArray()['authorizationFingerprint']);
    }
}
