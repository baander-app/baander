<?php

declare(strict_types=1);

namespace App\Party\Infrastructure;

use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Port\PartyMediaAccessPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\PlaybackAccessInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Applies Transcode's playback authority, the check that also guards stream signing and manifests.
 */
final readonly class PartyMediaAccess implements PartyMediaAccessPortInterface
{
    public function __construct(
        private PlaybackAccessInterface $playback,
    ) {
    }

    public function assertCanPlay(Uuid $videoId): void
    {
        if (!$this->canPlay($videoId)) {
            throw PartyMediaNotFoundException::video();
        }
    }

    private function canPlay(Uuid $videoId): bool
    {
        try {
            $this->playback->assertAccess($videoId);
        } catch (AccessDeniedException) {
            return false;
        }

        return true;
    }
}
