<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Files of one disc menu session below the shared converted-media storage. The worker writes
 * them and the web tier serves them; both derive every path from the session and a number.
 */
interface DiscMenuFilesInterface
{
    /** Creates the session directory when missing and returns it. */
    public function directory(Uuid $sessionId): string;

    /** MPEG program stream of one runtime cell. */
    public function cellPath(Uuid $sessionId, int $cell): string;

    /** Browser MP4 of one presentation. */
    public function presentationPath(Uuid $sessionId, int $sequence): string;

    /** RGBA PNG of one overlay revision. */
    public function overlayPath(Uuid $sessionId, int $revision): string;

    /** RGBA PNG of one overlay revision with the selected button in its activated colours. */
    public function actionOverlayPath(Uuid $sessionId, int $revision): string;

    /**
     * Creates the session's private runtime scratch when missing and returns it: a directory only
     * the worker's user may enter, outside the files the web tier serves.
     */
    public function scratchDirectory(Uuid $sessionId): string;

    /** Removes the session directory and its scratch with everything in them. */
    public function remove(Uuid $sessionId): void;

    /** @return list<Uuid> the sessions that have a directory or a scratch on disk */
    public function sessionIds(): array;

    /** Bytes of the session's files, its scratch included. */
    public function bytes(Uuid $sessionId): int;
}
