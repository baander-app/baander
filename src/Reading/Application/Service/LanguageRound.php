<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Application\Message\FindLanguagesMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/** Asks for a round that finds the languages of titles, after work that is done and stays done without it. */
final readonly class LanguageRound
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function start(): void
    {
        try {
            $this->bus->dispatch(new FindLanguagesMessage());
        } catch (Throwable $failure) {
            $this->logger->warning('Could not start finding the languages of titles; the hourly job does.', ['exception' => $failure]);
        }
    }
}
