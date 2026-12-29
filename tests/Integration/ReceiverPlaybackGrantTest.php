<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Application\Service\ReceiverPlaybackGrantCoordinator;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;
use App\Session\Application\Port\ReceiverPlaybackGrantStoreInterface;

final class ReceiverPlaybackGrantTest extends TestCase
{
    use OwnershipPersistenceHarness {
        setUp as harnessSetUp;
    }

    private ReceiverPlaybackGrantCoordinator $grants;
    private MutableMediaAccess $access;
    private Uuid $owner;
    private Uuid $destination;
    private string $destinationPublicId;
    private PublicId $track;
    private PlaybackStoreInterface $playbackStore;
    private TransactionPortInterface $transactions;

    protected function setUp(): void
    {
        $this->harnessSetUp();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $store = $container->get(ReceiverPlaybackGrantStoreInterface::class);
        $this->playbackStore = $container->get(PlaybackStoreInterface::class);
        $this->transactions = $container->get(TransactionPortInterface::class);
        $this->access = new MutableMediaAccess();
        $this->grants = new ReceiverPlaybackGrantCoordinator($store, $this->playbackStore, $this->transactions, $this->access);

        $this->owner = $this->createUser();
        $this->track = new PublicId();
        $this->destinationPublicId = (new PublicId())->toString();
        $this->destination = Uuid::generate();
        $this->manager->persist(new PlaybackDestinationEntity(
            $this->destination,
            PublicId::fromString($this->destinationPublicId),
            $this->owner,
            Uuid::generate(),
            Uuid::generate(),
            'Living room receiver',
            ['song', 'video'],
            new \DateTimeImmutable(),
            'tv',
        ));
        $this->manager->flush();
        $this->transactions->run(function (): void {
            $session = $this->playbackStore->lockSession($this->owner->toString());
            $session->control('load', new PlaybackMedia('song', $this->track), [$this->track->toString()], 0, 0.0, PlaybackState::Paused);
            $this->playbackStore->saveSession($session);
        });
    }

    public function testIssuedGrantIsScopedHashedAndRevocable(): void
    {
        $issued = $this->issue();
        $tokenHash = $this->manager->getConnection()->fetchOne(
            'SELECT token_hash FROM receiver_playback_grants WHERE id = :id',
            ['id' => $issued['id']],
        );
        self::assertSame(hash('sha256', $issued['token']), $tokenHash);
        self::assertNotSame($issued['token'], $tokenHash);

        $resolved = $this->grants->resolve($issued['token']);
        self::assertNotNull($resolved);
        self::assertSame($this->track->toString(), $resolved['media_public_id']);
        self::assertSame($this->destination->toString(), $resolved['destination_id']);
        self::assertNull($this->grants->resolve('not-a-token'));

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $issued['renewalToken']);
        $tokenRenewed = $this->grants->renewWithToken($issued['id'], $issued['renewalToken']);
        self::assertArrayHasKey('expiresAt', $tokenRenewed);
        $renewed = $this->grants->renew($this->owner, $issued['id']);
        self::assertArrayHasKey('expiresAt', $renewed);
        $unknown = str_repeat('f', 64);
        self::assertNull($this->grants->resolve($unknown));

        $this->grants->revoke($this->owner, $issued['id']);
        self::assertNull($this->grants->resolve($issued['token']));
        $this->expectException(ConflictException::class);
        $this->grants->renew($this->owner, $issued['id']);
    }

    public function testExpiredGrantAndWrongOwnerCannotRenew(): void
    {
        $issued = $this->issue(lifetime: 60);
        $this->manager->getConnection()->executeStatement(
            "UPDATE receiver_playback_grants SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE id = :id",
            ['id' => $issued['id']],
        );
        self::assertNull($this->grants->resolve($issued['token']));

        $refused = false;
        try {
            $this->grants->renew($this->owner, $issued['id']);
        } catch (ConflictException) {
            $refused = true;
        }
        self::assertTrue($refused, 'An expired grant must not renew.');

        $other = $this->issue();
        $secondOwner = Uuid::generate();
        $this->manager->persist(new UserEntity(new PublicId(), 'Other owner', 'other-' . $secondOwner . '@baander.app', 'unused'));
        $this->manager->flush();
        $this->expectException(ConflictException::class);
        $this->grants->renew($secondOwner, $other['id']);
    }

    public function testLibraryAccessRemovalBlocksRenewalAndIssueRequiresCurrentMedia(): void
    {
        $issued = $this->issue();
        $this->access->allow = false;
        $refused = false;
        try {
            $this->grants->renew($this->owner, $issued['id']);
        } catch (ConflictException) {
            $refused = true;
        }
        self::assertTrue($refused, 'Renewal must recheck library access.');
        $this->access->allow = true;
        $this->grants->renew($this->owner, $issued['id']);

        $this->expectException(ConflictException::class);
        $this->issue(media: new PublicId());
    }

    public function testHlsDescriptorIsStoredAndReturnedWithTheGrant(): void
    {
        $job = new PublicId();
        $video = new PublicId();
        $this->transactions->run(function () use ($video): void {
            $session = $this->playbackStore->lockSession($this->owner->toString());
            $session->control('load', new PlaybackMedia('video', $video), null, null, 0.0, PlaybackState::Paused);
            $this->playbackStore->saveSession($session);
        });
        $issued = $this->issue(['kind' => 'hls', 'renditionSet' => $job . '.3', 'jobs' => [['jobId' => $job->toString(), 'generation' => 3]]], media: $video, kind: 'video');
        self::assertSame('hls', $issued['delivery']['kind']);
        self::assertSame($job->toString(), $issued['delivery']['jobs'][0]['jobId']);
        $renewed = $this->grants->renew($this->owner, $issued['id']);
        self::assertSame('hls', $renewed['delivery']['kind']);
        self::assertSame($job->toString(), $renewed['delivery']['jobs'][0]['jobId']);
        self::assertSame(3, $renewed['delivery']['jobs'][0]['generation']);
        self::assertSame($job . '.3', $renewed['delivery']['renditionSet']);
    }

    /**
     * @param array<string, mixed> $delivery
     * @return array<string, mixed>
     */
    private function issue(array $delivery = ['kind' => 'original'], int $lifetime = 300, ?PublicId $media = null, string $kind = 'song'): array
    {
        return $this->grants->issue($this->owner, [
            'destinationId' => $this->destinationPublicId,
            'mediaKind' => $kind,
            'mediaPublicId' => ($media ?? $this->track)->toString(),
            'delivery' => $delivery,
            'lifetimeSeconds' => $lifetime,
        ]);
    }
}

final class MutableMediaAccess implements PlaybackMediaAccessInterface
{
    public bool $allow = true;

    public function assertTrackAccess(Uuid $owner, PublicId $track, ?PublicId $party = null): void
    {
        if (!$this->allow) {
            throw new PlaybackMediaUnavailable();
        }
    }

    public function assertTracksAccess(Uuid $owner, array $tracks): void
    {
        if (!$this->allow) {
            throw new PlaybackMediaUnavailable();
        }
    }

    public function assertVideoAccess(Uuid $owner, PublicId $video, ?PublicId $party = null): void
    {
        if (!$this->allow) {
            throw new PlaybackMediaUnavailable();
        }
    }

    public function assertSpokenAccess(Uuid $owner, PublicId $item): void
    {
        if (!$this->allow) {
            throw new PlaybackMediaUnavailable();
        }
    }

    public function videoScope(Uuid $owner, PublicId $video, ?PublicId $party = null): LibraryReadScope
    {
        if (!$this->allow) {
            throw new PlaybackMediaUnavailable();
        }

        return LibraryReadScope::none();
    }
}
