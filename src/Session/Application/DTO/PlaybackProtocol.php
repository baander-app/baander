<?php

declare(strict_types=1);

namespace App\Session\Application\DTO;

use App\Session\Domain\Model\Playback\PlaybackCommandType;
use App\Session\Domain\Model\Playback\PlaybackMedia;

/** The closed lists that a playback request can name. */
final class PlaybackProtocol
{
    public const array MEDIA_KINDS = PlaybackMedia::KINDS;

    public const array CONTROLS = PlaybackCommandType::CONTROLS;

    /** What a destination declares: the kinds of media it plays, and what else it can do. One that plays spoken items also sets their rate. */
    public const array CAPABILITIES = [...self::MEDIA_KINDS, 'volume', 'subtitle-rendering'];
}
