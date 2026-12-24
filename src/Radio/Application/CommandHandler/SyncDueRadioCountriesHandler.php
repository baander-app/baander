<?php

declare(strict_types=1);

namespace App\Radio\Application\CommandHandler;

use App\Radio\Application\Command\SyncDueRadioCountriesCommand;
use App\Radio\Application\Port\CountrySubscriptionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SyncDueRadioCountriesHandler
{
    public function __construct(private CountrySubscriptionPortInterface $subscriptions)
    {
    }

    /** @return string the run's outcome, which the scheduler records */
    #[AsMessageHandler]
    public function __invoke(SyncDueRadioCountriesCommand $command): string
    {
        $queued = $this->subscriptions->queueDueSyncs();

        return sprintf('Queued the station sync of %d %s.', $queued, $queued === 1 ? 'country' : 'countries');
    }
}
