<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Exception;

use App\Shared\Application\Exception\InvalidInputException;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Tells a member why a podcast was not added, with the reason as a word that an app can tell apart. */
final class SubscriptionRefusedException extends InvalidInputException implements TranslatableInterface
{
    private const array MESSAGES = [
        'no_address' => 'This is no address. That of a podcast begins with https://.',
        'needs_password' => 'This address holds a name and a password, which Bånder does not keep. Ask the publisher for an address of your own.',
        'not_public' => 'No public address was found under this name. Check the spelling; addresses in your own network do not work.',
        'no_answer' => 'Nothing answered at this address. Check it, or try again later.',
        'refused' => 'The publisher refused. Check whether the address still holds your key.',
        'not_found' => 'There is nothing at this address. Check the spelling.',
        'gone' => 'The publisher took this podcast away.',
        'too_large' => 'What is at this address is too large for the list of a podcast.',
        'no_podcast' => 'There is no podcast at this address. Look for a link named RSS on its page.',
        'guest_account' => 'A guest cannot subscribe to podcasts.',
        'subscribing_disabled' => 'Your account may not subscribe to podcasts. An administrator can allow it.',
        'too_many_subscriptions' => 'You have as many podcasts as this server allows. End one, or ask an administrator.',
        'library_not_kept' => 'The podcasts of this library come from a folder. Choose one that Bånder keeps.',
        'library_not_open' => 'You can no longer open the library that this podcast was meant for.',
        'no_list' => 'This is no list of podcasts. Look for an export as OPML in the other app.',
        'list_too_large' => 'This file is too large for a list of podcasts.',
        'list_too_long' => 'This list has more than 1,000 podcasts. Divide it, and bring one part after the other.',
        'too_many_awaited' => 'Bånder still has 1,000 podcasts of your earlier lists. Wait until they are added, or remove the note about those that could not be.',
        'not_your_subscription' => 'Somebody else subscribed to this podcast. They or an administrator can end it.',
    ];

    public function __construct(public readonly FeedRefusal|SubscriptionRefusal $reason)
    {
        parent::__construct(self::MESSAGES[$reason->value], ['reason' => $reason->value]);
    }

    #[\Override]
    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.subscription.' . $this->reason->value, [], 'spoken_audio', $locale);
    }
}
