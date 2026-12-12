<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Doctrine\Repository\PartyItemRepository;
use App\Party\Infrastructure\Doctrine\Repository\PartyParticipantRepository;
use App\Party\Infrastructure\Doctrine\Repository\SyncedPartySessionRepository;
use App\Party\Infrastructure\Doctrine\WatchMembershipLookup;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;

final class WatchMembershipLookupTest extends TestCase
{
    private Connection $connection;
    private EntityManager $manager;
    private WatchMembershipLookup $lookup;
    private string $schema;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $this->schema = 'watch_membership_' . bin2hex(random_bytes(8));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach (['party_sessions', 'party_items', 'party_participants'] as $table) {
            ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, $table);
        }
        $this->manager = ArtistImportIdentityRace::entityManager($this->connection);
        $this->lookup = new WatchMembershipLookup($this->connection);
    }

    protected function tearDown(): void
    {
        if (!isset($this->connection)) {
            return;
        }
        $this->manager->clear();
        $this->connection->executeStatement('SET search_path TO public');
        $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
        $this->connection->close();
    }

    public function testOnlyTheHostAndMembersOfAnActivePartyWhoseCurrentItemIsTheExactVideoAreWatching(): void
    {
        $host = Uuid::v7();
        $member = Uuid::v7();
        $video = Uuid::v7();
        $party = $this->party($host, $video, $member);

        self::assertTrue($this->lookup->isWatching($host, $video));
        self::assertTrue($this->lookup->isWatching($member, $video));
        self::assertFalse($this->lookup->isWatching(Uuid::v7(), $video));
        self::assertFalse($this->lookup->isWatching($host, Uuid::v7()));
        self::assertFalse($this->lookup->isWatching($member, Uuid::v7()));
        $this->connection->executeStatement('UPDATE party_sessions SET ended_at = now() WHERE id = :id', ['id' => $party->getId()->toString()]);
        self::assertFalse($this->lookup->isWatching($host, $video));
        self::assertFalse($this->lookup->isWatching($member, $video));
    }

    public function testWatchingFollowsThePartysCurrentItem(): void
    {
        $host = Uuid::v7();
        $video = Uuid::v7();
        $next = Uuid::v7();
        $party = $this->party($host, $video);
        $item = PartyItem::queue($party, MediaKind::Video, $next, $host, position: 1);
        (new PartyItemRepository($this->manager))->save($item);
        self::assertFalse($this->lookup->isWatching($host, $next), 'A queued item that is not current is not watched.');

        $party->cue($item);
        (new SyncedPartySessionRepository($this->manager))->save($party);

        self::assertTrue($this->lookup->isWatching($host, $next));
        self::assertFalse($this->lookup->isWatching($host, $video));
    }

    public function testLeavingAPartyIsObservedWithoutReusingAManagedParticipation(): void
    {
        $host = Uuid::v7();
        $member = Uuid::v7();
        $video = Uuid::v7();
        $this->party($host, $video, $member);
        self::assertTrue($this->lookup->isWatching($member, $video));

        $this->connection->executeStatement(
            "UPDATE party_participants SET left_at = now(), left_reason = 'left' WHERE user_id = :user",
            ['user' => $member->toString()],
        );

        self::assertFalse($this->lookup->isWatching($member, $video));
        self::assertTrue($this->lookup->isWatching($host, $video));
    }

    public function testAJamWhoseCurrentItemIsTheSongIsWatchedForThatSong(): void
    {
        $host = Uuid::v7();
        $member = Uuid::v7();
        $song = Uuid::v7();
        $this->started(PartyKind::Jam, MediaKind::Song, $song, $host, $member);

        self::assertTrue($this->lookup->isWatching($host, $song));
        self::assertTrue($this->lookup->isWatching($member, $song));
        self::assertFalse($this->lookup->isWatching(Uuid::v7(), $song));
        self::assertFalse($this->lookup->isWatching($member, Uuid::v7()));
    }

    /** A stored watch party whose current item is the video, with its host and the members taking part. */
    private function party(Uuid $host, Uuid $video, Uuid ...$members): SyncedPartySession
    {
        return $this->started(PartyKind::WatchParty, MediaKind::Video, $video, $host, ...$members);
    }

    private function started(PartyKind $kind, MediaKind $mediaKind, Uuid $media, Uuid $host, Uuid ...$members): SyncedPartySession
    {
        $sessions = new SyncedPartySessionRepository($this->manager);
        $participants = new PartyParticipantRepository($this->manager);
        $party = SyncedPartySession::create($host, $kind);
        $sessions->save($party);
        $item = PartyItem::queue($party, $mediaKind, $media, $host, position: 0);
        (new PartyItemRepository($this->manager))->save($item);
        $party->cue($item);
        $sessions->save($party);
        foreach ([$host, ...$members] as $user) {
            $participants->save(PartyParticipant::join($user, $party->getId()));
        }

        return $party;
    }
}
