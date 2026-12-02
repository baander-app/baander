<?php

declare(strict_types=1);

namespace App\Transcode\Application\Service;

use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\Exception\TranscodeSessionLimitException;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PlaybackAccessInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodePublicViewInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A member's private disc menu sessions, one per player. Opening one checks the viewer's playback
 * access and the disc's menu support before any session or capacity is taken; every later call
 * answers only the session's owner through the playback client that opened it, and another
 * owner's or client's session looks like an unknown one. A disc menu is one of the member's video
 * sessions: an open takes room in the member's share as a transcode start does.
 */
final readonly class DiscMenuSessions
{
    public function __construct(
        private DiscMenuSessionStoreInterface $store,
        private DiscMenuFilesInterface $files,
        private DiscTitleVideoLookupInterface $titles,
        private PlaybackAccessInterface $access,
        private TranscodePublicViewInterface $publicView,
        private MediaExecutionPolicy $executionPolicy,
        private TranscodeSessionShare $share,
        private TranscodeExecutionOwnershipPort $ownership,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * Opens a session for the player, closing the player's open one.
     *
     * @throws NotFoundException when the video is unknown or the viewer may not play it
     * @throws ConflictException when the video is no disc title, or this server encodes no video, which a menu needs
     * @throws TranscodeSessionLimitException when the member's other video sessions cannot give way
     */
    public function open(Uuid $ownerId, Uuid $clientId, PublicId $videoPublicId): DiscMenuSessionView
    {
        $videoId = $this->publicView->videoId($videoPublicId) ?? throw self::videoNotFound();
        try {
            $this->access->assertAccess($videoId);
        } catch (AccessDeniedException) {
            throw self::videoNotFound();
        }
        $source = $this->titles->discSourceForVideo($videoPublicId)
            ?? throw new ConflictException('This video does not come from a disc backup with a menu.', ['reason' => 'disc_menu_unavailable']);
        if (!$this->executionPolicy->permits(MediaOperation::VideoEncode)) {
            throw new ConflictException('This server does not encode video, which disc menus need.', ['reason' => 'disc_menu_unsupported']);
        }

        return $this->transaction->run(function () use ($ownerId, $clientId, $videoId, $videoPublicId): DiscMenuSessionView {
            // In a transcode start's lock order: the member's lock, the video row, then the sessions that give way.
            $this->share->lock($ownerId);
            $this->ownership->lockAdmission($videoId);
            $this->share->makeRoomForDiscMenu($ownerId, $videoId, $clientId);

            return $this->store->open(new Uuid(), $ownerId, $clientId, $videoPublicId);
        });
    }

    /** @throws NotFoundException for an unknown or another player's session */
    public function read(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): DiscMenuSessionView
    {
        return $this->store->read($sessionId, $ownerId, $clientId) ?? throw self::sessionNotFound();
    }

    /**
     * @throws NotFoundException for an unknown or another player's session
     * @throws ConflictException when the session's status does not take the input
     */
    public function input(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, DiscMenuControl $control): DiscMenuSessionView
    {
        return $this->store->queueInput($sessionId, $ownerId, $clientId, $control) ?? throw self::sessionNotFound();
    }

    public function close(Uuid $sessionId, Uuid $ownerId, Uuid $clientId): void
    {
        $this->store->close($sessionId, $ownerId, $clientId);
    }

    /**
     * Where the presentation's video is or will be written.
     *
     * @throws NotFoundException for an unknown or another player's session
     */
    public function presentationPath(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, int $sequence): string
    {
        $this->read($sessionId, $ownerId, $clientId);

        return $this->files->presentationPath($sessionId, $sequence);
    }

    /**
     * Where the overlay image of the revision is or will be written; with the action flag, the
     * image of the selected button in its activated colours.
     *
     * @throws NotFoundException for an unknown or another player's session
     */
    public function overlayPath(Uuid $sessionId, Uuid $ownerId, Uuid $clientId, int $revision, bool $action = false): string
    {
        $this->read($sessionId, $ownerId, $clientId);

        return $action
            ? $this->files->actionOverlayPath($sessionId, $revision)
            : $this->files->overlayPath($sessionId, $revision);
    }

    private static function videoNotFound(): NotFoundException
    {
        return new NotFoundException('Video not found.');
    }

    private static function sessionNotFound(): NotFoundException
    {
        return new NotFoundException('Disc menu session not found.');
    }
}
