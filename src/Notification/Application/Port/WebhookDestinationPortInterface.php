<?php

declare(strict_types=1);

namespace App\Notification\Application\Port;

use App\Notification\Application\Exception\WebhookDestinationUncheckedException;

interface WebhookDestinationPortInterface
{
    /**
     * @return array{host: string, ips: list<string>}|null null when the destination is not allowed or has no address
     *
     * @throws WebhookDestinationUncheckedException when the address could not be looked up at the moment
     */
    public function resolve(string $url): ?array;
}
