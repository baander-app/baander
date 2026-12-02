<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

/**
 * The video slot a disc menu session needs to encode. A session parked in a title gives it back
 * and asks again before its menu resumes; no native work may run while it holds none.
 */
interface DiscMenuSlotInterface
{
    /**
     * Whether the session holds a slot now. Takes up a slot granted since the last call.
     *
     * @throws DiscMenuFailure when the slot can no longer be granted
     */
    public function held(): bool;

    /** Gives the slot back. No native work may run until a slot is held again. */
    public function release(): void;

    /** Asks for a slot once; held() answers when it is granted. */
    public function request(): void;
}
