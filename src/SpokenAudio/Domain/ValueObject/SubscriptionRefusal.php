<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Why an account cannot subscribe to a podcast or to those of a list, or end a subscription. */
enum SubscriptionRefusal: string
{
    case Guest = 'guest_account';
    case NotAllowed = 'subscribing_disabled';
    /** The server allows an account no more of them. */
    case TooMany = 'too_many_subscriptions';
    /** The library has its podcasts from a folder. */
    case NotKept = 'library_not_kept';
    /** The library of an awaited subscription is one that the member can open no more. */
    case LibraryNotOpen = 'library_not_open';

    /** A file is no list of podcasts, or has no address in it. */
    case NoList = 'no_list';
    case ListTooLarge = 'list_too_large';
    case ListTooLong = 'list_too_long';

    /** The account awaits as many as it can from earlier lists. */
    case TooManyAwaited = 'too_many_awaited';

    /** Somebody else subscribed. */
    case NotYours = 'not_your_subscription';
}
