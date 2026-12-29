<?php

declare(strict_types=1);

namespace App\Session\Domain\Model\Playback;

/**
 * The words of the playback protocol for a command. The checks of the database, the web client's
 * parser and the client core keep the same lists; PlaybackProtocolVocabularyTest compares them.
 */
final class PlaybackCommandType
{
    /** What a member can ask of the device that plays. */
    public const array CONTROLS = ['play', 'pause', 'seek', 'load', 'stop', 'volume', 'queue', 'subtitle', 'rate'];

    /** Everything a device can be sent: the steps of a transfer and the automatic next episode as well. */
    public const array VALUES = ['prepare', 'quiesce', 'start', 'observe', 'advance', ...self::CONTROLS];
}
