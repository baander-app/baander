<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\ObservedPlaybackState;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\Uuid;
use LogicException;

final class PlaybackTransferMedia
{
    /** @param list<string> $capabilities */
    public static function authorize(ListeningSession $session, array $capabilities, PlaybackMediaAccessInterface $access): void
    {
        $media = $session->media();
        if ($media === null) {
            return;
        }
        self::assertPlays($capabilities, $media);
        try {
            self::assertAccess($session->getUserId(), $media, $access);
        } catch (PlaybackMediaUnavailable $refusal) {
            if ($media->kind === 'song' || $session->desiredState() !== PlaybackState::Stopped || $session->observedState() !== ObservedPlaybackState::Stopped) {
                throw $refusal;
            }
            $session->clearStoppedMediaBesideQueue();
        }
    }

    /** @param list<string> $capabilities what the destination declared */
    public static function assertPlays(array $capabilities, PlaybackMedia $media): void
    {
        if (!in_array($media->kind, $capabilities, true)) {
            throw new ConflictException('The destination cannot play this media kind.');
        }
    }

    /** @throws PlaybackMediaUnavailable */
    public static function assertAccess(Uuid $owner, PlaybackMedia $media, PlaybackMediaAccessInterface $access): void
    {
        match ($media->kind) {
            'song' => $access->assertTrackAccess($owner, $media->publicId),
            'video' => $access->assertVideoAccess($owner, $media->publicId),
            'spoken' => $access->assertSpokenAccess($owner, $media->publicId),
            default => throw new LogicException('No rule says who may play media of the kind ' . $media->kind . '.'),
        };
    }
}
