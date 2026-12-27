<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Session\Application\Port\ReceiverPlaybackGrantStoreInterface;
use App\Session\Application\Port\PlaybackStoreInterface;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

/** Issues and checks receiver delivery capabilities without exposing browser credentials. */
final readonly class ReceiverPlaybackGrantCoordinator implements ReceiverPlaybackGrantInterface
{
    public const int DEFAULT_LIFETIME_SECONDS = 300;
    public const int MAX_LIFETIME_SECONDS = 3600;
    public const int MAX_RENEWED_LIFETIME_SECONDS = 86400;
    public const int RENEWAL_SECONDS = 300;

    public function __construct(
        private ReceiverPlaybackGrantStoreInterface $grants,
        private PlaybackStoreInterface $sessions,
        private TransactionPortInterface $transactions,
        private PlaybackMediaAccessInterface $access,
    ) {}

    public function issue(Uuid $owner, array $input): array
    {
        try {
            $ownerId = $owner->toString();
            $destinationId = $this->requiredString($input, 'destinationId');
            $mediaKind = $this->mediaKind($input);
            $mediaPublicId = PublicId::fromString($this->requiredString($input, 'mediaPublicId'))->toString();
            $delivery = $this->delivery($mediaKind, $input['delivery'] ?? []);
            $lifetime = $input['lifetimeSeconds'] ?? self::DEFAULT_LIFETIME_SECONDS;
            if (!is_int($lifetime) || $lifetime < 1 || $lifetime > self::MAX_LIFETIME_SECONDS) {
                throw new InvalidArgumentException('Receiver grant lifetime is out of range.');
            }
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }

        $token = bin2hex(random_bytes(32));
        $renewalToken = bin2hex(random_bytes(32));
        $grantId = (new Uuid())->toString();

        return $this->transactions->run(function () use ($owner, $ownerId, $destinationId, $mediaKind, $mediaPublicId, $delivery, $lifetime, $token, $renewalToken, $grantId): array {
            $session = $this->sessions->lockSession($ownerId);
            $destination = $this->grants->destination($ownerId, $destinationId)
                ?? throw new ConflictException('The playback destination was not found.');
            $this->assertSelected($ownerId, $session->getId()->toString(), $destination['id'], $mediaKind, $mediaPublicId);
            $this->assertLibraryAccess($owner, $mediaKind, $mediaPublicId);

            $now = new \DateTimeImmutable();
            $expiresAt = $now->modify('+' . $lifetime . ' seconds');
            $this->grants->insert([
                'id' => $grantId,
                'user_id' => $ownerId,
                'session_id' => $session->getId()->toString(),
                'destination_id' => $destination['id'],
                'media_kind' => $mediaKind,
                'media_public_id' => $mediaPublicId,
                'delivery' => $delivery,
                'token_hash' => hash('sha256', $token),
                'renewal_token_hash' => hash('sha256', $renewalToken),
                'created_at' => $now->format(\DateTimeInterface::ATOM),
                'expires_at' => $expiresAt->format(\DateTimeInterface::ATOM),
            ]);

            return [
                'id' => $grantId,
                'token' => $token,
                'renewalToken' => $renewalToken,
                'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
                'mediaKind' => $mediaKind,
                'mediaPublicId' => $mediaPublicId,
                'destinationId' => $destinationId,
                'delivery' => $delivery,
            ];
        });
    }

    public function renew(Uuid $owner, string $grantId): array
    {
        $ownerId = $owner->toString();
        try {
            $grantId = Uuid::fromString($grantId)->toString();
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('The receiver playback grant identifier is invalid.', previous: $error);
        }

        return $this->transactions->run(function () use ($owner, $ownerId, $grantId): array {
            // The cascade of an account deletion reaches the session before its grants.
            $this->sessions->lockSession($ownerId);
            $grant = $this->grants->find($ownerId, $grantId)
                ?? throw new ConflictException('The receiver playback grant is unavailable.');
            $now = new \DateTimeImmutable();
            if ($grant['revoked_at'] !== null || new \DateTimeImmutable($grant['expires_at']) <= $now) {
                throw new ConflictException('The receiver playback grant is no longer active.');
            }
            $this->assertSelected($ownerId, $grant['session_id'], $grant['destination_id'], $grant['media_kind'], $grant['media_public_id']);
            $this->assertLibraryAccess($owner, $grant['media_kind'], $grant['media_public_id']);

            $latest = new \DateTimeImmutable($grant['created_at']);
            $latest = $latest->modify('+' . self::MAX_RENEWED_LIFETIME_SECONDS . ' seconds');
            $expiresAt = $now->modify('+' . self::RENEWAL_SECONDS . ' seconds');
            if ($expiresAt > $latest) {
                $expiresAt = $latest;
            }
            if ($expiresAt <= $now) {
                throw new ConflictException('The receiver playback grant can no longer be renewed.');
            }
            $updated = $this->grants->renew($ownerId, $grantId, $expiresAt)
                ?? throw new ConflictException('The receiver playback grant is no longer active.');

            return [
                'id' => $grantId,
                'expiresAt' => (new \DateTimeImmutable($updated['expires_at']))->format(\DateTimeInterface::ATOM),
                'mediaKind' => $grant['media_kind'],
                'mediaPublicId' => $grant['media_public_id'],
                'destinationId' => $grant['destination_id'],
                'delivery' => $grant['delivery'],
            ];
        });
    }

    public function renewWithToken(string $grantId, #[\SensitiveParameter] string $renewalToken): array
    {
        try {
            $grantId = Uuid::fromString($grantId)->toString();
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('The receiver playback grant identifier is invalid.', previous: $error);
        }
        if ($renewalToken === '' || preg_match('/^[a-f0-9]{64}$/D', $renewalToken) !== 1) {
            throw new ConflictException('The receiver playback grant is unavailable.');
        }

        return $this->transactions->run(function () use ($grantId, $renewalToken): array {
            $hash = hash('sha256', $renewalToken);
            $this->sessions->lockSession($this->grants->ownerOfRenewal($grantId, $hash)
                ?? throw new ConflictException('The receiver playback grant is unavailable.'));
            $grant = $this->grants->findActiveWithRenewalHash($grantId, $hash)
                ?? throw new ConflictException('The receiver playback grant is unavailable.');
            $now = new \DateTimeImmutable();
            $this->assertSelected($grant['user_id'], $grant['session_id'], $grant['destination_id'], $grant['media_kind'], $grant['media_public_id']);
            $this->assertLibraryAccess(Uuid::fromString($grant['user_id']), $grant['media_kind'], $grant['media_public_id']);
            $latest = (new \DateTimeImmutable($grant['created_at']))->modify('+' . self::MAX_RENEWED_LIFETIME_SECONDS . ' seconds');
            $expiresAt = $now->modify('+' . self::RENEWAL_SECONDS . ' seconds');
            if ($expiresAt > $latest) {
                $expiresAt = $latest;
            }
            if ($expiresAt <= $now) {
                throw new ConflictException('The receiver playback grant can no longer be renewed.');
            }
            $updated = $this->grants->renew($grant['user_id'], $grantId, $expiresAt)
                ?? throw new ConflictException('The receiver playback grant is no longer active.');

            return [
                'id' => $grantId,
                'expiresAt' => (new \DateTimeImmutable($updated['expires_at']))->format(\DateTimeInterface::ATOM),
                'mediaKind' => $grant['media_kind'],
                'mediaPublicId' => $grant['media_public_id'],
                'destinationId' => $grant['destination_id'],
                'delivery' => $grant['delivery'],
            ];
        });
    }

    public function revoke(Uuid $owner, string $grantId): void
    {
        try {
            $this->grants->revoke($owner->toString(), Uuid::fromString($grantId)->toString());
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('The receiver playback grant identifier is invalid.', previous: $error);
        }
    }

    public function resolve(string $token): ?array
    {
        if ($token === '' || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }
        $grant = $this->grants->activeByTokenHash(hash('sha256', $token));
        if ($grant === null) {
            return null;
        }
        try {
            $this->assertSelected($grant['user_id'], $grant['session_id'], $grant['destination_id'], $grant['media_kind'], $grant['media_public_id']);
        } catch (ConflictException) {
            return null;
        }

        return $grant;
    }

    public function revokeSession(Uuid $owner, string $sessionId): void
    {
        try {
            $this->grants->revokeForSession($owner->toString(), Uuid::fromString($sessionId)->toString());
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('The playback session identifier is invalid.', previous: $error);
        }
    }

    public function revokeDestination(Uuid $owner, string $destinationId): void
    {
        try {
            $this->grants->revokeForDestination($owner->toString(), Uuid::fromString($destinationId)->toString());
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException('The playback destination identifier is invalid.', previous: $error);
        }
    }

    /** @param array<string,mixed> $input */
    private function mediaKind(array $input): string
    {
        $kind = $this->requiredString($input, 'mediaKind');
        if (!in_array($kind, ['song', 'video'], true)) {
            throw new InvalidArgumentException('Unsupported receiver media kind.');
        }

        return $kind;
    }

    /** @param array<string,mixed> $input */
    private function requiredString(array $input, string $field): string
    {
        $value = $input[$field] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('Receiver grant field %s is required.', $field));
        }

        return $value;
    }

    /**
     * A destination may have the media of a session that is not stopped, and the title that the
     * session's open transfer starts there, which becomes the session's media at the commit.
     */
    private function assertSelected(string $owner, string $sessionId, string $destinationId, string $mediaKind, string $mediaPublicId): void
    {
        $selects = static fn(?array $media): bool => ($media['kind'] ?? null) === $mediaKind && ($media['publicId'] ?? null) === $mediaPublicId;
        // The transfer is read first: resolve() holds no lock, and a commit between the reads in the
        // other order would show it the session's earlier media and no open transfer.
        if ($selects($this->startingTitle($owner, $sessionId, $destinationId))) {
            return;
        }
        $session = $this->grants->sessionPlayback($owner, $sessionId)
            ?? throw new ConflictException('The playback session is unavailable.');
        if ($session['desired_state'] === PlaybackState::Stopped->value) {
            throw new ConflictException('The playback session is stopped.');
        }
        if (!$selects($session['media'])) {
            throw new ConflictException('The media is not the current playback item.');
        }
    }

    /** @return array<string,mixed>|null The media that an open transfer to the destination brought, until the transfer runs out of time. */
    private function startingTitle(string $owner, string $sessionId, string $destinationId): ?array
    {
        $transfer = $this->sessions->currentTransfer($sessionId);
        // An uncertain transfer is one whose time ran out after its target was shown the start.
        if ($transfer === null || $transfer['state'] === 'uncertain'
            || new \DateTimeImmutable($transfer['expires_at']) <= new \DateTimeImmutable()
            || $this->sessions->endpoint($owner, $transfer['target_incarnation_id'])['destination_id'] !== $destinationId) {
            return null;
        }

        return $this->sessions->transferredTitle($sessionId, $transfer['request_id'])['media'] ?? null;
    }

    private function assertLibraryAccess(Uuid $owner, string $mediaKind, string $mediaPublicId): void
    {
        try {
            $media = PublicId::fromString($mediaPublicId);
            if ($mediaKind === 'song') {
                $this->access->assertTrackAccess($owner, $media);
            } else {
                $this->access->assertVideoAccess($owner, $media);
            }
        } catch (PlaybackMediaUnavailable) {
            throw new ConflictException('Playback media is unavailable.');
        }
    }

    /**
     * @param mixed $delivery
     * @return array<string, mixed>
     */
    private function delivery(string $mediaKind, mixed $delivery): array
    {
        if ($delivery === [] || $delivery === null) {
            return ['kind' => 'original'];
        }
        if (!is_array($delivery) || !is_string($delivery['kind'] ?? null)) {
            throw new InvalidArgumentException('Receiver delivery must name its kind.');
        }
        if ($mediaKind === 'song') {
            if ($delivery['kind'] === 'original') {
                return ['kind' => 'original'];
            }
            if ($delivery['kind'] !== 'rendition') {
                throw new InvalidArgumentException('Unsupported receiver track delivery.');
            }
            $format = $delivery['format'] ?? null;
            if (!is_string($format) || !in_array($format, ['mp3', 'aac', 'opus'], true)) {
                throw new InvalidArgumentException('Unsupported receiver audio format.');
            }
            $result = ['kind' => 'rendition', 'format' => $format];
            if (array_key_exists('bitrate', $delivery)) {
                $bitrate = $delivery['bitrate'];
                if (!is_int($bitrate) || $bitrate < 1 || $bitrate > 512000) {
                    throw new InvalidArgumentException('Invalid receiver audio bitrate.');
                }
                $result['bitrate'] = $bitrate;
            }

            return $result;
        }
        if ($delivery['kind'] === 'original') {
            return ['kind' => 'original'];
        }
        if ($delivery['kind'] !== 'hls') {
            throw new InvalidArgumentException('Unsupported receiver video delivery.');
        }
        $renditionSet = $delivery['renditionSet'] ?? '';
        if (!is_string($renditionSet) || ($renditionSet !== '' && preg_match('/^[0-9a-zA-Z_-]{21}\.[1-9][0-9]*(,[0-9a-zA-Z_-]{21}\.[1-9][0-9]*){0,2}$/D', $renditionSet) !== 1)) {
            throw new InvalidArgumentException('Invalid receiver rendition set.');
        }
        $jobs = $delivery['jobs'] ?? null;
        if (!is_array($jobs) || $jobs === [] || !array_is_list($jobs) || count($jobs) > 3) {
            throw new InvalidArgumentException('Receiver HLS delivery requires admitted jobs.');
        }
        $normalized = [];
        $seen = [];
        foreach ($jobs as $job) {
            if (!is_array($job) || !is_string($job['jobId'] ?? null) || !is_int($job['generation'] ?? null) || $job['generation'] < 1) {
                throw new InvalidArgumentException('Invalid receiver HLS job.');
            }
            try {
                $jobId = PublicId::fromString($job['jobId'])->toString();
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException('Invalid receiver HLS job identifier.', previous: $error);
            }
            if (isset($seen[$jobId])) {
                throw new InvalidArgumentException('Receiver HLS jobs must be unique.');
            }
            $seen[$jobId] = true;
            $normalized[] = ['jobId' => $jobId, 'generation' => $job['generation']];
        }
        $result = ['kind' => 'hls', 'renditionSet' => $renditionSet, 'jobs' => $normalized];
        if (isset($delivery['requestId'])) {
            if (!is_string($delivery['requestId'])) {
                throw new InvalidArgumentException('Invalid receiver transcode request identity.');
            }
            try {
                $result['requestId'] = Uuid::fromString($delivery['requestId'])->toString();
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException('Invalid receiver transcode request identity.', previous: $error);
            }
        }

        return $result;
    }
}
