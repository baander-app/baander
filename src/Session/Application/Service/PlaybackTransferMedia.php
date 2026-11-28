<?php

declare(strict_types=1);

namespace App\Session\Application\Service;

use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Session\Domain\Model\ListeningSession\ListeningSession;
use App\Session\Domain\Model\Playback\ObservedPlaybackState;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Shared\Application\Exception\ConflictException;

final class PlaybackTransferMedia
{
    /** @param list<string> $capabilities */
    public static function authorize(ListeningSession $session, array $capabilities, PlaybackMediaAccessInterface $access): void
    {
        $media = $session->media();
        if ($media === null) {
            return;
        }
        if (!in_array($media->kind, $capabilities, true)) {
            throw new ConflictException('The destination cannot play this media kind.');
        }
        if ($media->kind === 'song') {
            $access->assertTrackAccess($session->getUserId(), $media->publicId);
            return;
        }
        try {
            $access->assertVideoAccess($session->getUserId(), $media->publicId);
        } catch (PlaybackMediaUnavailable $refusal) {
            if ($session->desiredState() !== PlaybackState::Stopped || $session->observedState() !== ObservedPlaybackState::Stopped) {
                throw $refusal;
            }
            $session->clearStoppedVideo();
        }
    }
}
