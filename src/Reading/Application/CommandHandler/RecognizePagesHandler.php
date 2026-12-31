<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\RecognizePagesCommand;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Reading\Application\Settings\ReadingSettingDefinitions;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class RecognizePagesHandler
{
    public function __construct(
        private SystemSettingsPortInterface $settings,
        private MessageBusInterface $bus,
    ) {
    }

    /** @return string what the run did, for the scheduled job's result */
    #[AsMessageHandler]
    public function __invoke(RecognizePagesCommand $command): string
    {
        if ($this->settings->get(ReadingSettingDefinitions::RECOGNIZE_TEXT) !== true) {
            return 'skipped: ' . ReadingSettingDefinitions::RECOGNIZE_TEXT . ' is off';
        }
        $this->bus->dispatch(new RecognizePagesMessage(automatic: true));

        return 'recognition requested';
    }
}
