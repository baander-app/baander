<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Why an account cannot subscribe to a podcast, or end a subscription. */
enum SubscriptionRefusal: string
{
    case Guest = 'guest_account';
    case NotAllowed = 'subscribing_disabled';
    /** The server allows an account no more of them. */
    case TooMany = 'too_many_subscriptions';
    /** The library has its podcasts from a folder. */
    case NotKept = 'library_not_kept';
    /** Somebody else subscribed. */
    case NotYours = 'not_your_subscription';
}
