<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A video session that counts toward its user's share. A transcode session counts while it is not
 * ended and still holds its job's execution, which runs in a video slot, waits for one within its
 * admission deadline or has finished. A disc menu session counts while it is open.
 */
final readonly class HeldTranscodeSession
{
    public function __construct(
        public Uuid $sessionId,
        /** The job whose execution the session holds; none for a disc menu session, whose media worker stops its runtime once the session ends. */
        public ?Uuid $jobId,
        public Uuid $videoId,
        /** The playback client: the request identity of a transcode session's job, or the player that opened a disc menu. */
        public string $requestId,
        /** The quality tier; none for a disc menu session. */
        public ?string $tier,
        /** The last playback report, control, stream signing or readiness that touched the session; for a disc menu, since when it has waited for its member. */
        public DateTimeImmutable $lastSignOfLife,
        /** Whether its execution or menu runtime runs in a video slot or waits for one; a finished execution and a title without a pop-up hold none. */
        public bool $holdsSlot,
    ) {
    }

    public static function discMenu(Uuid $sessionId, Uuid $videoId, string $clientId, DateTimeImmutable $idleSince, bool $holdsSlot): self
    {
        return new self($sessionId, null, $videoId, $clientId, null, $idleSince, $holdsSlot);
    }

    public function isDiscMenu(): bool
    {
        return $this->jobId === null;
    }

    /** Whether the session is the open disc menu of the given player. */
    public function isMenuOf(string $requestId): bool
    {
        return $this->isDiscMenu() && $this->requestId === $requestId;
    }

    /**
     * Whether the session belongs to the client playback a start continues: the same video and client
     * session. A player's disc menu belongs to every playback of that player, since the titles it
     * starts are other videos.
     */
    public function belongsTo(Uuid $videoId, string $requestId): bool
    {
        return $this->requestId === $requestId && ($this->isDiscMenu() || $this->videoId->equals($videoId));
    }
}
