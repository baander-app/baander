<?php

declare(strict_types=1);

namespace App\Session\Application\DTO;

final class PlaybackDestinationKind
{
    /** The kinds a playback endpoint may register as: a browser tab, a TV, a phone or tablet, or an external receiver run by a companion or Cast receiver. */
    public const array VALUES = ['browser', 'tv', 'mobile', 'dlna', 'cast'];

    /**
     * The kinds whose endpoint runs Bånder's own player and answers for it itself, so that its
     * acknowledgements and reports prove what it plays. The never-effective settlement, the release
     * of a confirmed paused or stopped runner that has gone, and the override apply to these kinds
     * only; a receiver of another kind would need a stop confirmation of its own.
     */
    public const array ANSWERS_FOR_ITS_PLAYER = ['browser', 'tv', 'mobile'];
}
