<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Why the file of an episode could not be fetched. */
enum FileFailure: string
{
    case NoAnswer = 'no_answer';
    /** The publisher's server refused, or the file is no longer there. */
    case Refused = 'refused';
    case NotFound = 'not_found';
    case NotPublic = 'not_public';
    case TooSlow = 'too_slow';
    case TooLarge = 'too_large';
    /** What came is no audio that the server plays. */
    case NotAudio = 'not_audio';
    /** The files that are kept leave no room, and none of them may go. */
    case StorageFull = 'storage_full';

    /** @return list<self> those after which another try can end differently without anybody doing something */
    public static function passing(): array
    {
        // A name server that is away looks like a name without a public address.
        return [self::NoAnswer, self::NotPublic, self::TooSlow];
    }

    public function isPassing(): bool
    {
        return in_array($this, self::passing(), true);
    }
}
