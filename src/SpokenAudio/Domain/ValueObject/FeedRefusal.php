<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Why a feed could not be read, or an address is none of a feed. */
enum FeedRefusal: string
{
    case NoAddress = 'no_address';
    /** The address holds a name and a password, which are not stored. */
    case NeedsPassword = 'needs_password';
    /** Nothing public is under this name, or nothing that answers over HTTPS. */
    case NotPublic = 'not_public';
    case NoAnswer = 'no_answer';
    /** The publisher's server refused, as it does without a valid key. */
    case Refused = 'refused';
    case NotFound = 'not_found';
    /** The publisher says that the feed is gone for good. */
    case Gone = 'gone';
    case TooLarge = 'too_large';
    case NoPodcast = 'no_podcast';
}
