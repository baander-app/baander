<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Application;

use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Application\Service\ReceiverPlaybackGrantCoordinator;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use PHPUnit\Framework\TestCase;
use App\Session\Application\Port\ReceiverPlaybackGrantStoreInterface;
use App\Shared\Application\Port\TransactionPortInterface;

final class ReceiverPlaybackGrantCoordinatorTest extends TestCase
{
    private Uuid $owner;
    private Uuid $destination;
    private PublicId $track;
    private FakeGrantStore $store;
    private FakePlaybackMediaAccess $access;
    private ListeningSession $session;
    /** @var array<string,mixed>|null The session's open transfer with its title. */
    private ?array $transfer = null;
    private ReceiverPlaybackGrantCoordinator $grants;

    protected function setUp(): void
    {
        $this->owner = Uuid::generate();
        $this->destination = Uuid::generate();
        $this->track = new PublicId();
        $this->store = new FakeGrantStore($this->destination, $this->owner);
        $this->access = new FakePlaybackMediaAccess();
        $this->session = $this->playingSession();
        $this->store->withSession($this->session);
        $playbackStore = $this->createStub(PlaybackStoreInterface::class);
        $playbackStore->method('lockSession')->willReturnCallback(fn(): ListeningSession => $this->session);
        $playbackStore->method('currentTransfer')->willReturnCallback(function (): ?array {
            $transfer = $this->transfer;
            $this->store->afterRead?->__invoke();

            return $transfer;
        });
        $playbackStore->method('endpoint')->willReturn(['destination_id' => $this->destination->toString()]);
        $playbackStore->method('transferredTitle')->willReturn(['media' => ['kind' => 'song', 'publicId' => $this->track->toString()]]);
        $this->grants = new ReceiverPlaybackGrantCoordinator(
            $this->store,
            $playbackStore,
            new ImmediateTransactions(),
            $this->access,
        );
    }

    public function testIssueReturnsOpaqueTokenAndHashesItForDelivery(): void
    {
        $issued = $this->issue();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $issued['token']);
        self::assertSame('original', $issued['delivery']['kind']);
        self::assertSame($this->track->toString(), $issued['mediaPublicId']);
        self::assertNotSame($issued['token'], $this->store->lastTokenHash);
        self::assertSame(hash('sha256', $issued['token']), $this->store->lastTokenHash);

        $resolved = $this->grants->resolve($issued['token']);
        self::assertNotNull($resolved);
        self::assertSame($this->track->toString(), $resolved['media_public_id']);
        self::assertNull($this->grants->resolve('not-a-token'));
    }

    public function testIssueRefusesMediaOutsideTheCurrentSelection(): void
    {
        $this->expectException(ConflictException::class);
        $this->issue(['kind' => 'original'], null, new PublicId());
    }

    public function testIssueRefusesStoppedSessionAndUnknownDestination(): void
    {
        $this->session->control('stop', null, null, null, null, null);
        $refused = false;
        try {
            $this->issue();
        } catch (ConflictException) {
            $refused = true;
        }
        self::assertTrue($refused, 'A stopped session must not issue a grant.');

        $this->session = $this->playingSession();
        $this->store->withSession($this->session);
        $this->expectException(ConflictException::class);
        $this->grants->issue($this->owner, [
            'destinationId' => (new PublicId())->toString(),
            'mediaKind' => 'song',
            'mediaPublicId' => $this->track->toString(),
        ]);
    }

    public function testResolveStopsWhenTheSessionMovesOrStops(): void
    {
        $issued = $this->issue();
        self::assertNotNull($this->grants->resolve($issued['token']));

        $this->session->control('load', new PlaybackMedia('song', new PublicId()), null, null, 0.0, PlaybackState::Paused);
        self::assertNull($this->grants->resolve($issued['token']));

        $this->session = $this->playingSession();
        $this->store->withSession($this->session);
        $this->session->control('stop', null, null, null, null, null);
        self::assertNull($this->grants->resolve($issued['token']));
    }

    public function testADeliveryBesideTheCommitOfItsTransferIsNotRefused(): void
    {
        $issued = $this->issue();
        $this->session->control('load', new PlaybackMedia('song', new PublicId()), null, null, 0.0, PlaybackState::Playing);
        $this->transfer = ['state' => 'starting', 'expires_at' => '2099-01-01T00:00:00Z', 'request_id' => Uuid::generate()->toString(),
            'target_incarnation_id' => Uuid::generate()->toString()];
        // The delivery holds no lock, so the transfer can commit between any two of its reads.
        $this->store->afterRead = function (): void {
            $this->transfer = null;
            $this->session = $this->playingSession();
            $this->store->withSession($this->session);
        };

        self::assertNotNull($this->grants->resolve($issued['token']));
    }

    public function testRenewRechecksLibraryAccessAndOwner(): void
    {
        $issued = $this->issue(['kind' => 'original'], 10);
        $renewed = $this->grants->renew($this->owner, $issued['id']);
        self::assertGreaterThan(new \DateTimeImmutable($issued['expiresAt']), new \DateTimeImmutable($renewed['expiresAt']));

        $this->expectException(ConflictException::class);
        $this->grants->renew(Uuid::generate(), $issued['id']);
    }

    public function testRenewIsRefusedAfterLibraryAccessIsRemovedAndRevocationStopsDelivery(): void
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
        $this->grants->revoke($this->owner, $issued['id']);
        self::assertNull($this->grants->resolve($issued['token']));
        $this->expectException(ConflictException::class);
        $this->grants->renew($this->owner, $issued['id']);
    }

    public function testDeliveryValidationAcceptsRenditionsAndHlsButRejectsUnknownShapes(): void
    {
        $issued = $this->issue(['kind' => 'rendition', 'format' => 'mp3', 'bitrate' => 128000]);
        self::assertSame(['kind' => 'rendition', 'format' => 'mp3', 'bitrate' => 128000], $issued['delivery']);

        $this->expectException(InvalidInputException::class);
        $this->issue(['kind' => 'rendition', 'format' => 'wav']);
    }

    /**
     * @param array<string, mixed> $delivery
     * @return array<string, mixed>
     */
    private function issue(array $delivery = ['kind' => 'original'], ?int $lifetime = null, ?PublicId $media = null): array
    {
        $input = [
            'destinationId' => $this->store->destinationPublicId,
            'mediaKind' => 'song',
            'mediaPublicId' => ($media ?? $this->track)->toString(),
            'delivery' => $delivery,
        ];
        if ($lifetime !== null) {
            $input['lifetimeSeconds'] = $lifetime;
        }

        return $this->grants->issue($this->owner, $input);
    }

    private function playingSession(): ListeningSession
    {
        $session = ListeningSession::create($this->owner, [$this->track->toString()], 0, 0.0);
        $session->control('load', new PlaybackMedia('song', $this->track), [$this->track->toString()], 0, 0.0, PlaybackState::Paused);

        return $session;
    }
}

final class ImmediateTransactions implements TransactionPortInterface
{
    public function run(callable $operation): mixed
    {
        return $operation();
    }
}

final class FakePlaybackMediaAccess implements PlaybackMediaAccessInterface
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

final class FakeGrantStore implements ReceiverPlaybackGrantStoreInterface
{
    public string $destinationPublicId;
    public ?string $lastTokenHash = null;
    public ?\Closure $afterRead = null;
    /** @var array<string, array<string, mixed>> */
    private array $grants = [];
    private ?ListeningSession $session = null;

    public function __construct(private readonly Uuid $destinationId, private readonly Uuid $owner)
    {
        $this->destinationPublicId = (new PublicId())->toString();
    }

    public function withSession(ListeningSession $session): void
    {
        $this->session = $session;
    }

    public function destination(string $owner, string $publicId): ?array
    {
        return $owner === $this->owner->toString() && $publicId === $this->destinationPublicId
            ? ['id' => $this->destinationId->toString(), 'public_id' => $publicId]
            : null;
    }

    public function insert(array $grant): void
    {
        $this->lastTokenHash = $grant['token_hash'];
        $this->grants[$grant['id']] = $grant + ['revoked_at' => null, 'renewed_at' => null];
    }

    public function activeByTokenHash(string $tokenHash): ?array
    {
        foreach ($this->grants as $grant) {
            if ($grant['token_hash'] === $tokenHash && $grant['revoked_at'] === null && new \DateTimeImmutable($grant['expires_at']) > new \DateTimeImmutable()) {
                return $grant;
            }
        }

        return null;
    }

    public function find(string $owner, string $grantId): ?array
    {
        $grant = $this->grants[$grantId] ?? null;

        return $grant !== null && $grant['user_id'] === $owner ? $grant : null;
    }

    public function sessionPlayback(string $owner, string $sessionId): array
    {
        $playback = ['media' => $this->session?->media()?->toArray(), 'desired_state' => $this->session?->desiredState()->value ?? 'stopped'];
        $this->afterRead?->__invoke();

        return $playback;
    }

    public function ownerOfRenewal(string $grantId, string $renewalTokenHash): ?string
    {
        return $this->findActiveWithRenewalHash($grantId, $renewalTokenHash)['user_id'] ?? null;
    }

    public function findActiveWithRenewalHash(string $grantId, string $renewalTokenHash): ?array
    {
        $grant = $this->grants[$grantId] ?? null;

        return $grant !== null && ($grant['renewal_token_hash'] ?? null) === $renewalTokenHash
            && $grant['revoked_at'] === null && new \DateTimeImmutable($grant['expires_at']) > new \DateTimeImmutable()
            ? $grant : null;
    }

    public function renew(string $owner, string $grantId, \DateTimeImmutable $expiresAt): ?array
    {
        $grant = $this->find($owner, $grantId);
        if ($grant === null || $grant['revoked_at'] !== null || new \DateTimeImmutable($grant['expires_at']) <= new \DateTimeImmutable()) {
            return null;
        }
        $this->grants[$grantId]['expires_at'] = $expiresAt->format(\DateTimeInterface::ATOM);
        $this->grants[$grantId]['renewed_at'] = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);

        return $this->grants[$grantId];
    }

    public function revoke(string $owner, string $grantId): void
    {
        if ($this->find($owner, $grantId) !== null) {
            $this->grants[$grantId]['revoked_at'] = (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM);
        }
    }

    public function revokeForSession(string $owner, string $sessionId): void
    {
    }

    public function revokeForDestination(string $owner, string $destinationId): void
    {
    }
}
